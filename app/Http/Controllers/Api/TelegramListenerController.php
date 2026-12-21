<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\TelegramIncomingEventRequest;
use App\Services\TelegramListenerService;
use App\Services\TelegramSyncTriggerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TelegramListenerController extends Controller
{
    public function event(
        TelegramIncomingEventRequest $request,
        TelegramListenerService $listenerService,
        TelegramSyncTriggerService $triggerService,
    ): JsonResponse {
        if (! $this->isAuthorized($request, $listenerService)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validated();

        $result = $triggerService->handleIncomingMessage(
            channelId: (string) $validated['channel_id'],
            messageText: (string) ($validated['message'] ?? ''),
            messageId: isset($validated['message_id']) ? (string) $validated['message_id'] : null,
        );

        return response()->json($result, 202);
    }

    public function bootstrap(
        Request $request,
        TelegramListenerService $listenerService,
    ): JsonResponse {
        if (! $this->isAuthorized($request, $listenerService)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        return response()->json($listenerService->bootstrapPayload());
    }

    private function isAuthorized(Request $request, TelegramListenerService $listenerService): bool
    {
        $expected = $listenerService->internalToken();
        $provided = (string) ($request->header('X-Internal-Token') ?? '');

        return $expected !== '' && hash_equals($expected, $provided);
    }
}
