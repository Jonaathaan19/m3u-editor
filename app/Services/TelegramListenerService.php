<?php

namespace App\Services;

use App\Enums\PlaylistSyncMode;
use App\Models\Playlist;
use App\Settings\GeneralSettings;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class TelegramListenerService
{
    public function __construct(
        private readonly GeneralSettings $settings,
    ) {}

    public function internalToken(): string
    {
        $configured = config('services.telegram_listener.token');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $appKey = (string) config('app.key');
        if ($appKey === '') {
            return '';
        }

        return hash_hmac('sha256', 'telegram-listener', $appKey);
    }

    public function isConnected(): bool
    {
        return (bool) $this->settings->telegram_sync_enabled
            && filled($this->settings->telegram_sync_session)
            && filled($this->settings->telegram_sync_api_id)
            && filled($this->settings->telegram_sync_api_hash);
    }

    /**
     * @return array{ok: bool, connected: bool, listening: bool, subscribed_count: int, error?: string}
     */
    public function health(): array
    {
        try {
            $response = $this->client(timeout: 5)->get('/health');
            if (! $response->successful()) {
                return [
                    'ok' => false,
                    'connected' => false,
                    'listening' => false,
                    'subscribed_count' => 0,
                    'error' => "HTTP {$response->status()}",
                ];
            }

            $data = $response->json();

            return [
                'ok' => true,
                'connected' => (bool) ($data['connected'] ?? false),
                'listening' => (bool) ($data['listening'] ?? false),
                'subscribed_count' => (int) ($data['subscribed_count'] ?? 0),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'connected' => false,
                'listening' => false,
                'subscribed_count' => 0,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Step 1 of MTProto login: request a verification code via Telegram.
     *
     * @return array{phone_code_hash: string}
     */
    public function sendCode(string $apiId, string $apiHash, string $phone): array
    {
        $response = $this->client(timeout: 20)->post('/auth/send-code', [
            'api_id' => (int) trim($apiId),
            'api_hash' => trim($apiHash),
            'phone' => trim($phone),
        ]);

        if (! $response->successful()) {
            throw new RuntimeException((string) ($response->json('error') ?? "Telegram listener error (HTTP {$response->status()})"));
        }

        $hash = (string) ($response->json('phone_code_hash') ?? '');
        if ($hash === '') {
            throw new RuntimeException('Telegram listener did not return a phone_code_hash.');
        }

        return ['phone_code_hash' => $hash];
    }

    /**
     * Step 2 of MTProto login: verify OTP (and optional 2FA password), persist encrypted session,
     * fetch subscribed channels, and push active playlist subscriptions to the listener.
     *
     * @return array{account_label: string, channels_count: int}
     */
    public function verifyCode(
        string $apiId,
        string $apiHash,
        string $phone,
        string $phoneCodeHash,
        string $code,
        ?string $password = null,
    ): array {
        $response = $this->client(timeout: 25)->post('/auth/verify-code', [
            'api_id' => (int) trim($apiId),
            'api_hash' => trim($apiHash),
            'phone' => trim($phone),
            'phone_code_hash' => trim($phoneCodeHash),
            'code' => trim($code),
            'password' => $password !== null && $password !== '' ? $password : null,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException((string) ($response->json('error') ?? "Verification failed (HTTP {$response->status()})"));
        }

        $sessionString = (string) ($response->json('session_string') ?? '');
        if ($sessionString === '') {
            throw new RuntimeException('Telegram listener did not return a session string.');
        }

        $accountLabel = (string) ($response->json('account_label') ?? trim($phone));

        $this->settings->telegram_sync_enabled = true;
        $this->settings->telegram_sync_api_id = Crypt::encryptString(trim($apiId));
        $this->settings->telegram_sync_api_hash = Crypt::encryptString(trim($apiHash));
        $this->settings->telegram_sync_phone = Crypt::encryptString(trim($phone));
        $this->settings->telegram_sync_session = Crypt::encryptString($sessionString);
        $this->settings->telegram_sync_account_label = $accountLabel;
        $this->settings->telegram_sync_connected_at = now()->toIso8601String();
        $this->settings->save();

        $channels = $this->refreshChannels();
        $this->syncSubscriptionsQuietly();

        return [
            'account_label' => $accountLabel,
            'channels_count' => count($channels),
        ];
    }

    /**
     * Fetch the connected account's subscribed channels/megagroups and cache them in GeneralSettings.
     *
     * @return array<int, array{id: string, title: string, is_private: bool}>
     */
    public function refreshChannels(): array
    {
        $credentials = $this->decryptedCredentials();
        if ($credentials === null) {
            throw new RuntimeException('Telegram account is not connected.');
        }

        $response = $this->client(timeout: 25)->post('/channels', [
            'api_id' => (int) $credentials['api_id'],
            'api_hash' => $credentials['api_hash'],
            'session_string' => $credentials['session_string'],
        ]);

        if (! $response->successful()) {
            throw new RuntimeException((string) ($response->json('error') ?? "Failed to fetch channels (HTTP {$response->status()})"));
        }

        $rawChannels = (array) ($response->json('channels') ?? []);
        $channels = [];
        foreach ($rawChannels as $channel) {
            if (! is_array($channel) || empty($channel['id']) || empty($channel['title'])) {
                continue;
            }
            $channels[] = [
                'id' => (string) $channel['id'],
                'title' => (string) $channel['title'],
                'is_private' => (bool) ($channel['is_private'] ?? false),
            ];
        }

        usort($channels, fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));

        $this->settings->telegram_sync_channels = $channels;
        $this->settings->save();

        return $channels;
    }

    /**
     * Disconnect the Telegram session on the worker and clear stored session data.
     */
    public function disconnect(): void
    {
        try {
            $this->client(timeout: 10)->post('/auth/disconnect');
        } catch (Throwable $e) {
            Log::warning('TelegramListenerService: disconnect call failed (clearing local session anyway)', [
                'error' => $e->getMessage(),
            ]);
        }

        $this->settings->telegram_sync_enabled = false;
        $this->settings->telegram_sync_session = null;
        $this->settings->telegram_sync_account_label = null;
        $this->settings->telegram_sync_connected_at = null;
        $this->settings->telegram_sync_channels = [];
        $this->settings->save();
    }

    /**
     * Push the current session and active subscribed playlist channel IDs to the listener worker.
     */
    public function syncSubscriptions(): void
    {
        $payload = $this->bootstrapPayload();

        $response = $this->client(timeout: 15)->post('/subscriptions', $payload);
        if (! $response->successful()) {
            throw new RuntimeException((string) ($response->json('error') ?? "Failed to sync subscriptions (HTTP {$response->status()})"));
        }
    }

    /**
     * Best-effort push of subscriptions (never throws — safe for Eloquent save hooks).
     */
    public function syncSubscriptionsQuietly(): void
    {
        if (! config('services.telegram_listener.enabled', true)) {
            return;
        }

        try {
            $this->syncSubscriptions();
        } catch (Throwable $e) {
            Log::debug('TelegramListenerService: unable to push subscriptions to listener', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Payload returned by /api/internal/telegram/bootstrap and sent to /subscriptions.
     *
     * @return array{enabled: bool, api_id: ?int, api_hash: ?string, session_string: ?string, channel_ids: array<int, string>}
     */
    public function bootstrapPayload(): array
    {
        $credentials = $this->decryptedCredentials();
        if ($credentials === null) {
            return [
                'enabled' => false,
                'api_id' => null,
                'api_hash' => null,
                'session_string' => null,
                'channel_ids' => [],
            ];
        }

        $channelIds = Playlist::query()
            ->where('auto_sync', true)
            ->where('is_network_playlist', false)
            ->whereIn('sync_mode', [PlaylistSyncMode::Telegram->value, PlaylistSyncMode::Both->value])
            ->whereNotNull('telegram_channel_id')
            ->where('telegram_channel_id', '!=', '')
            ->distinct()
            ->pluck('telegram_channel_id')
            ->map(fn ($id): string => (string) $id)
            ->values()
            ->all();

        return [
            'enabled' => true,
            'api_id' => (int) $credentials['api_id'],
            'api_hash' => $credentials['api_hash'],
            'session_string' => $credentials['session_string'],
            'channel_ids' => $channelIds,
        ];
    }

    /**
     * Cached channels formatted as Select options for Filament forms.
     *
     * @return array<string, string>
     */
    public function channelOptions(): array
    {
        $options = [];
        foreach ($this->settings->telegram_sync_channels as $channel) {
            $id = (string) ($channel['id'] ?? '');
            $title = (string) ($channel['title'] ?? '');
            if ($id === '' || $title === '') {
                continue;
            }
            $suffix = ! empty($channel['is_private']) ? ' '.__('(Private)') : '';
            $options[$id] = $title.$suffix;
        }

        return $options;
    }

    public function channelTitleById(?string $channelId): ?string
    {
        if (blank($channelId)) {
            return null;
        }

        foreach ($this->settings->telegram_sync_channels as $channel) {
            if ((string) ($channel['id'] ?? '') === $channelId) {
                return (string) ($channel['title'] ?? $channelId);
            }
        }

        return null;
    }

    /**
     * @return array{api_id: string, api_hash: string, session_string: string}|null
     */
    private function decryptedCredentials(): ?array
    {
        if (! $this->isConnected()) {
            return null;
        }

        try {
            return [
                'api_id' => Crypt::decryptString((string) $this->settings->telegram_sync_api_id),
                'api_hash' => Crypt::decryptString((string) $this->settings->telegram_sync_api_hash),
                'session_string' => Crypt::decryptString((string) $this->settings->telegram_sync_session),
            ];
        } catch (Throwable $e) {
            Log::warning('TelegramListenerService: failed to decrypt stored Telegram credentials', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function client(int $timeout = 10): PendingRequest
    {
        $baseUrl = rtrim((string) config('services.telegram_listener.url', 'http://127.0.0.1:36810'), '/');

        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout($timeout)
            ->withHeaders([
                'X-Internal-Token' => $this->internalToken(),
            ]);
    }
}
