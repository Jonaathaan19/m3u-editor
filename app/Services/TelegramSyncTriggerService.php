<?php

namespace App\Services;

use App\Enums\PlaylistSyncMode;
use App\Jobs\ProcessM3uImport;
use App\Models\Playlist;
use App\Rules\ValidRegexPattern;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TelegramSyncTriggerService
{
    public function __construct(
        private readonly SyncPipelineService $pipeline,
    ) {}

    /**
     * Handle an incoming Telegram channel post and trigger eligible playlist syncs.
     *
     * @return array{channel_id: string, matched: int, queued: int, skipped: array<int, array{playlist_id: int, reason: string}>}
     */
    public function handleIncomingMessage(string $channelId, string $messageText = '', ?string $messageId = null): array
    {
        $playlists = Playlist::query()
            ->where('auto_sync', true)
            ->where('is_network_playlist', false)
            ->whereIn('sync_mode', [PlaylistSyncMode::Telegram->value, PlaylistSyncMode::Both->value])
            ->where('telegram_channel_id', $channelId)
            ->get();

        $queued = 0;
        $skipped = [];

        foreach ($playlists as $playlist) {
            $regexResult = $this->evaluateMessageRegex($playlist->telegram_message_regex, $messageText, $playlist->id);
            if (! $regexResult['matched']) {
                $skipped[] = [
                    'playlist_id' => $playlist->id,
                    'reason' => 'regex_mismatch',
                ];

                continue;
            }

            $lock = Cache::lock("playlist-telegram-sync:{$playlist->id}", 10);

            if (! $lock->get()) {
                $skipped[] = [
                    'playlist_id' => $playlist->id,
                    'reason' => 'locked',
                ];

                continue;
            }

            try {
                $playlist->refresh();

                if ($playlist->isProcessing()) {
                    $skipped[] = [
                        'playlist_id' => $playlist->id,
                        'reason' => 'already_processing',
                    ];

                    continue;
                }

                $cooldownMinutes = max(0, (int) ($playlist->telegram_cooldown_minutes ?? 5));
                if (
                    $cooldownMinutes > 0
                    && $playlist->telegram_last_triggered_at !== null
                    && $playlist->telegram_last_triggered_at->diffInSeconds(now()) < ($cooldownMinutes * 60)
                ) {
                    $skipped[] = [
                        'playlist_id' => $playlist->id,
                        'reason' => 'cooldown',
                    ];

                    continue;
                }

                $playlist->update([
                    'telegram_last_triggered_at' => now(),
                    'telegram_last_message_preview' => $this->formatMessagePreview($messageText),
                    'telegram_last_matched_text' => $regexResult['match_text'],
                    'resync_attempt' => 0,
                ]);

                $syncRun = $this->pipeline->startImport($playlist, trigger: 'telegram');
                ProcessM3uImport::dispatch($playlist, true, syncRunId: $syncRun->id);
                $queued++;

                Log::info('TelegramSyncTrigger: queued playlist sync from Telegram channel post', [
                    'playlist_id' => $playlist->id,
                    'channel_id' => $channelId,
                    'message_id' => $messageId,
                    'matched_text' => $regexResult['match_text'],
                    'sync_run_id' => $syncRun->id,
                ]);
            } finally {
                $lock->release();
            }
        }

        return [
            'channel_id' => $channelId,
            'matched' => $playlists->count(),
            'queued' => $queued,
            'skipped' => $skipped,
        ];
    }

    /**
     * Evaluate the playlist's optional regex against the incoming Telegram message.
     *
     * @return array{matched: bool, match_text: ?string}
     */
    private function evaluateMessageRegex(?string $pattern, string $messageText, int $playlistId): array
    {
        $trimmed = trim((string) $pattern);

        if ($trimmed === '') {
            return ['matched' => true, 'match_text' => null];
        }

        $compiled = ValidRegexPattern::compile($trimmed, 'imu');
        $matches = [];
        $result = @preg_match($compiled, $messageText, $matches);

        if ($result === false) {
            Log::warning('TelegramSyncTrigger: invalid regex pattern configured on playlist', [
                'playlist_id' => $playlistId,
                'pattern' => $trimmed,
            ]);

            return ['matched' => false, 'match_text' => null];
        }

        if ($result !== 1) {
            return ['matched' => false, 'match_text' => null];
        }

        $matchedText = Str::of((string) ($matches[0] ?? ''))
            ->squish()
            ->limit(80)
            ->toString();

        return [
            'matched' => true,
            'match_text' => $matchedText !== '' ? $matchedText : null,
        ];
    }

    private function formatMessagePreview(string $messageText): ?string
    {
        $cleaned = preg_replace('/^\s*[-=_─━*]{3,}\s*$/mu', '', $messageText) ?? $messageText;
        $cleaned = preg_replace('/[-=_─━]{5,}/u', ' ', $cleaned) ?? $cleaned;

        $preview = Str::of($cleaned)
            ->squish()
            ->limit(120)
            ->toString();

        return $preview !== '' ? $preview : null;
    }
}
