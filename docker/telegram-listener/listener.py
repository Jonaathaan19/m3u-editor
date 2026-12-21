#!/usr/bin/env python3
"""
Local MTProto Telegram listener worker for m3u-editor.

Runs inside the container under supervisord on 127.0.0.1:36810.
Handles OTP/2FA login, channel listing, and real-time private channel
NewMessage forwarding back to Laravel's internal API.
"""

import asyncio
import hashlib
import hmac
import logging
import os
import time
from typing import Optional

from aiohttp import ClientSession, ClientTimeout, web
from telethon import TelegramClient, events
from telethon.errors import SessionPasswordNeededError
from telethon.sessions import StringSession
from telethon.tl.types import Channel

logging.basicConfig(
    level=os.environ.get("TELEGRAM_LISTENER_LOG_LEVEL", "INFO").upper(),
    format="[telegram-listener] %(asctime)s %(levelname)s %(message)s",
)
logger = logging.getLogger("telegram-listener")

HOST = os.environ.get("TELEGRAM_LISTENER_HOST", "127.0.0.1")
PORT = int(os.environ.get("TELEGRAM_LISTENER_PORT", "36810"))
LARAVEL_URL = os.environ.get("TELEGRAM_LARAVEL_INTERNAL_URL", "http://127.0.0.1").rstrip("/")
ENV_FILE = os.environ.get("TELEGRAM_LARAVEL_ENV_FILE", "/var/www/html/.env")


def read_dotenv_value(key: str) -> str:
    try:
        with open(ENV_FILE, "r", encoding="utf-8") as fh:
            for raw_line in fh:
                line = raw_line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                k, v = line.split("=", 1)
                if k.strip() == key:
                    val = v.strip()
                    if len(val) >= 2 and val[0] == val[-1] and val[0] in ("'", '"'):
                        val = val[1:-1]
                    return val.strip()
    except OSError:
        return ""
    return ""


def resolve_internal_token() -> str:
    explicit = os.environ.get("TELEGRAM_LISTENER_TOKEN", "").strip() or read_dotenv_value("TELEGRAM_LISTENER_TOKEN")
    if explicit:
        return explicit

    app_key = os.environ.get("APP_KEY", "").strip() or read_dotenv_value("APP_KEY")
    if not app_key:
        return ""

    return hmac.new(app_key.encode("utf-8"), b"telegram-listener", hashlib.sha256).hexdigest()


INTERNAL_TOKEN = resolve_internal_token()


def get_internal_token() -> str:
    global INTERNAL_TOKEN
    if not INTERNAL_TOKEN:
        INTERNAL_TOKEN = resolve_internal_token()
    return INTERNAL_TOKEN


class ListenerState:
    def __init__(self) -> None:
        self.client: Optional[TelegramClient] = None
        self.api_id: Optional[int] = None
        self.api_hash: Optional[str] = None
        self.session_string: Optional[str] = None
        self.subscribed_channel_ids: set[str] = set()
        self.pending_auth: dict[str, tuple[TelegramClient, float]] = {}
        self.lock = asyncio.Lock()

    async def cleanup_stale_pending(self) -> None:
        now = time.time()
        stale = [k for k, (_, ts) in self.pending_auth.items() if now - ts > 300]
        for key in stale:
            client, _ = self.pending_auth.pop(key)
            try:
                await client.disconnect()
            except Exception:
                pass

    async def start_client(
        self,
        api_id: int,
        api_hash: str,
        session_string: str,
        channel_ids: list[str],
    ) -> None:
        async with self.lock:
            self.subscribed_channel_ids = {str(cid) for cid in channel_ids if cid}

            same_session = (
                self.client is not None
                and self.client.is_connected()
                and self.api_id == api_id
                and self.api_hash == api_hash
                and self.session_string == session_string
            )
            if same_session:
                logger.info("Updated subscriptions (%d channels)", len(self.subscribed_channel_ids))
                return

            await self._disconnect_unlocked()

            client = TelegramClient(StringSession(session_string), api_id, api_hash)
            await client.connect()
            if not await client.is_user_authorized():
                await client.disconnect()
                raise RuntimeError("Stored Telegram session is no longer authorized.")

            @client.on(events.NewMessage)
            async def on_new_message(event: events.NewMessage.Event) -> None:
                chat_id = str(event.chat_id)
                if chat_id not in self.subscribed_channel_ids:
                    return

                await forward_event_to_laravel(
                    channel_id=chat_id,
                    message=event.raw_text or "",
                    message_id=str(event.id),
                )

            self.client = client
            self.api_id = api_id
            self.api_hash = api_hash
            self.session_string = session_string
            logger.info(
                "Connected to Telegram MTProto; watching %d channel(s)",
                len(self.subscribed_channel_ids),
            )

    async def disconnect(self) -> None:
        async with self.lock:
            await self._disconnect_unlocked()
            self.subscribed_channel_ids.clear()

    async def _disconnect_unlocked(self) -> None:
        if self.client is not None:
            try:
                await self.client.disconnect()
            except Exception:
                pass
        self.client = None
        self.api_id = None
        self.api_hash = None
        self.session_string = None


state = ListenerState()


async def forward_event_to_laravel(channel_id: str, message: str, message_id: str) -> None:
    token = get_internal_token()
    if not token:
        logger.warning("Cannot forward event: internal token is empty")
        return

    url = f"{LARAVEL_URL}/api/internal/telegram/event"
    headers = {"X-Internal-Token": token}
    payload = {
        "channel_id": channel_id,
        "message": message[:4096],
        "message_id": message_id,
    }

    try:
        async with ClientSession(timeout=ClientTimeout(total=10)) as session:
            async with session.post(url, json=payload, headers=headers) as resp:
                if resp.status >= 400:
                    body = await resp.text()
                    logger.warning("Laravel event callback failed (%s): %s", resp.status, body[:300])
                else:
                    logger.info("Forwarded message %s from channel %s", message_id, channel_id)
    except Exception as exc:
        logger.warning("Error forwarding event to Laravel: %s", exc)


async def bootstrap_from_laravel() -> None:
    url = f"{LARAVEL_URL}/api/internal/telegram/bootstrap"

    # Wait for nginx + php-fpm to become ready on container boot
    for attempt in range(1, 16):
        await asyncio.sleep(3 if attempt == 1 else 5)
        token = get_internal_token()
        if not token:
            continue
        headers = {"X-Internal-Token": token}
        try:
            async with ClientSession(timeout=ClientTimeout(total=10)) as session:
                async with session.get(url, headers=headers) as resp:
                    if resp.status != 200:
                        continue
                    data = await resp.json()
                    if data.get("enabled") and data.get("session_string"):
                        await state.start_client(
                            api_id=int(data["api_id"]),
                            api_hash=str(data["api_hash"]),
                            session_string=str(data["session_string"]),
                            channel_ids=list(data.get("channel_ids") or []),
                        )
                    else:
                        logger.info("Telegram sync not enabled; listener idle")
                    return
        except Exception as exc:
            logger.debug("Bootstrap attempt %d failed: %s", attempt, exc)

    logger.warning("Startup bootstrap timed out waiting for Laravel")


@web.middleware
async def auth_middleware(request: web.Request, handler):
    token = get_internal_token()
    provided = request.headers.get("X-Internal-Token", "")
    if not token or not hmac.compare_digest(token, provided):
        return web.json_response({"error": "Unauthorized"}, status=401)
    return await handler(request)


async def handle_health(_request: web.Request) -> web.Response:
    connected = state.client is not None and state.client.is_connected()
    return web.json_response(
        {
            "ok": True,
            "connected": connected,
            "listening": connected and len(state.subscribed_channel_ids) > 0,
            "subscribed_count": len(state.subscribed_channel_ids),
        }
    )


async def handle_send_code(request: web.Request) -> web.Response:
    await state.cleanup_stale_pending()
    body = await request.json()
    api_id = int(body.get("api_id") or 0)
    api_hash = str(body.get("api_hash") or "").strip()
    phone = str(body.get("phone") or "").strip()

    if not api_id or not api_hash or not phone:
        return web.json_response({"error": "api_id, api_hash, and phone are required."}, status=422)

    client = TelegramClient(StringSession(), api_id, api_hash)
    try:
        await client.connect()
        sent = await client.send_code_request(phone)
        state.pending_auth[sent.phone_code_hash] = (client, time.time())
        return web.json_response({"phone_code_hash": sent.phone_code_hash})
    except Exception as exc:
        await client.disconnect()
        return web.json_response({"error": str(exc)}, status=400)


async def handle_verify_code(request: web.Request) -> web.Response:
    await state.cleanup_stale_pending()
    body = await request.json()
    api_id = int(body.get("api_id") or 0)
    api_hash = str(body.get("api_hash") or "").strip()
    phone = str(body.get("phone") or "").strip()
    phone_code_hash = str(body.get("phone_code_hash") or "").strip()
    code = str(body.get("code") or "").strip()
    password = body.get("password")

    pending = state.pending_auth.get(phone_code_hash)
    if pending is None:
        return web.json_response(
            {"error": "Verification session expired. Please request a new code."},
            status=400,
        )

    client, _ = pending
    try:
        try:
            await client.sign_in(phone=phone, code=code, phone_code_hash=phone_code_hash)
        except SessionPasswordNeededError:
            if not password:
                return web.json_response(
                    {"error": "Two-factor authentication password is required."},
                    status=422,
                )
            await client.sign_in(password=str(password))

        me = await client.get_me()
        session_string = client.session.save()
        account_label = f"@{me.username}" if getattr(me, "username", None) else (
            f"{getattr(me, 'first_name', '')} {getattr(me, 'last_name', '')}".strip() or phone
        )

        state.pending_auth.pop(phone_code_hash, None)
        await client.disconnect()

        await state.start_client(
            api_id=api_id,
            api_hash=api_hash,
            session_string=session_string,
            channel_ids=list(state.subscribed_channel_ids),
        )

        return web.json_response(
            {
                "session_string": session_string,
                "account_label": account_label,
            }
        )
    except Exception as exc:
        return web.json_response({"error": str(exc)}, status=400)


async def handle_channels(request: web.Request) -> web.Response:
    body = await request.json()
    api_id = int(body.get("api_id") or 0)
    api_hash = str(body.get("api_hash") or "").strip()
    session_string = str(body.get("session_string") or "").strip()

    if not api_id or not api_hash or not session_string:
        return web.json_response({"error": "Missing credentials."}, status=422)

    use_active = (
        state.client is not None
        and state.client.is_connected()
        and state.session_string == session_string
    )
    client = state.client if use_active else TelegramClient(StringSession(session_string), api_id, api_hash)

    try:
        if not use_active:
            await client.connect()

        channels = []
        async for dialog in client.iter_dialogs():
            entity = dialog.entity
            if isinstance(entity, Channel):
                channels.append(
                    {
                        "id": str(dialog.id),
                        "title": dialog.name or str(dialog.id),
                        "is_private": not bool(getattr(entity, "username", None)),
                    }
                )

        return web.json_response({"channels": channels})
    except Exception as exc:
        return web.json_response({"error": str(exc)}, status=400)
    finally:
        if not use_active:
            await client.disconnect()


async def handle_subscriptions(request: web.Request) -> web.Response:
    body = await request.json()
    if not body.get("enabled") or not body.get("session_string"):
        await state.disconnect()
        return web.json_response({"ok": True, "listening": False, "subscribed_count": 0})

    try:
        await state.start_client(
            api_id=int(body["api_id"]),
            api_hash=str(body["api_hash"]),
            session_string=str(body["session_string"]),
            channel_ids=list(body.get("channel_ids") or []),
        )
        return web.json_response(
            {
                "ok": True,
                "listening": len(state.subscribed_channel_ids) > 0,
                "subscribed_count": len(state.subscribed_channel_ids),
            }
        )
    except Exception as exc:
        return web.json_response({"error": str(exc)}, status=400)


async def handle_disconnect(_request: web.Request) -> web.Response:
    await state.disconnect()
    return web.json_response({"ok": True})


async def on_startup(app: web.Application) -> None:
    app["bootstrap_task"] = asyncio.create_task(bootstrap_from_laravel())


async def on_cleanup(app: web.Application) -> None:
    task = app.get("bootstrap_task")
    if task is not None:
        task.cancel()
    await state.disconnect()


def create_app() -> web.Application:
    app = web.Application(middlewares=[auth_middleware])
    app.router.add_get("/health", handle_health)
    app.router.add_post("/auth/send-code", handle_send_code)
    app.router.add_post("/auth/verify-code", handle_verify_code)
    app.router.add_post("/channels", handle_channels)
    app.router.add_post("/subscriptions", handle_subscriptions)
    app.router.add_post("/auth/disconnect", handle_disconnect)
    app.on_startup.append(on_startup)
    app.on_cleanup.append(on_cleanup)
    return app


if __name__ == "__main__":
    logger.info("Starting Telegram MTProto listener on %s:%s", HOST, PORT)
    web.run_app(create_app(), host=HOST, port=PORT, print=None)
