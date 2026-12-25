<?php

declare(strict_types=1);

use App\Enums\PlaylistSyncMode;
use App\Enums\Status;
use App\Filament\Resources\Playlists\Pages\EditPlaylist;
use App\Jobs\ProcessM3uImport;
use App\Models\Playlist;
use App\Models\User;
use App\Services\TelegramListenerService;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Bus::fake();
    Http::preventStrayRequests();
    config()->set('services.telegram_listener.token', 'test-internal-telegram-token');
    config()->set('services.telegram_listener.url', 'http://127.0.0.1:36810');

    $this->user = User::factory()->admin()->create();
    $this->actingAs($this->user);
});

it('rejects unauthorized internal telegram event and bootstrap callbacks', function () {
    $this->postJson('/api/internal/telegram/event', [
        'channel_id' => '-1001234567890',
        'message' => 'US | SPORTS updated',
    ])->assertUnauthorized();

    $this->postJson('/api/internal/telegram/event', [
        'channel_id' => '-1001234567890',
        'message' => 'US | SPORTS updated',
    ], ['X-Internal-Token' => 'wrong-token'])->assertUnauthorized();

    $this->getJson('/api/internal/telegram/bootstrap', [
        'X-Internal-Token' => 'wrong-token',
    ])->assertUnauthorized();
});

it('dispatches ProcessM3uImport when a matching telegram channel posts an update', function () {
    $telegramPlaylist = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'sync_mode' => PlaylistSyncMode::Telegram,
        'telegram_channel_id' => '-1001111111111',
        'telegram_cooldown_minutes' => 5,
        'resync_attempt' => 2,
    ]);

    $bothPlaylist = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'sync_mode' => PlaylistSyncMode::Both,
        'telegram_channel_id' => '-1001111111111',
        'telegram_cooldown_minutes' => 5,
    ]);

    $cronOnlyPlaylist = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'sync_mode' => PlaylistSyncMode::Cron,
        'telegram_channel_id' => '-1001111111111',
    ]);

    $disabledPlaylist = Playlist::factory()->for($this->user)->create([
        'auto_sync' => false,
        'sync_mode' => PlaylistSyncMode::Telegram,
        'telegram_channel_id' => '-1001111111111',
    ]);

    $otherChannelPlaylist = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'sync_mode' => PlaylistSyncMode::Telegram,
        'telegram_channel_id' => '-1009999999999',
    ]);

    $response = $this->postJson('/api/internal/telegram/event', [
        'channel_id' => '-1001111111111',
        'message' => "US | SPORTS updated\nAdded 4 new channels",
        'message_id' => '9876',
    ], ['X-Internal-Token' => 'test-internal-telegram-token']);

    $response->assertAccepted()
        ->assertJson([
            'channel_id' => '-1001111111111',
            'matched' => 2,
            'queued' => 2,
            'skipped' => [],
        ]);

    Bus::assertDispatched(ProcessM3uImport::class, 2);
    Bus::assertDispatched(ProcessM3uImport::class, fn (ProcessM3uImport $job) => $job->playlist->id === $telegramPlaylist->id);
    Bus::assertDispatched(ProcessM3uImport::class, fn (ProcessM3uImport $job) => $job->playlist->id === $bothPlaylist->id);
    Bus::assertNotDispatched(ProcessM3uImport::class, fn (ProcessM3uImport $job) => in_array($job->playlist->id, [
        $cronOnlyPlaylist->id,
        $disabledPlaylist->id,
        $otherChannelPlaylist->id,
    ], true));

    $telegramPlaylist->refresh();
    expect($telegramPlaylist->telegram_last_triggered_at)->not->toBeNull()
        ->and($telegramPlaylist->telegram_last_message_preview)->toBe('US | SPORTS updated Added 4 new channels')
        ->and($telegramPlaylist->resync_attempt)->toBe(0);
});

it('skips telegram sync when playlist is already processing or within cooldown', function () {
    $processingPlaylist = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'status' => Status::Processing,
        'sync_mode' => PlaylistSyncMode::Telegram,
        'telegram_channel_id' => '-1002222222222',
        'telegram_cooldown_minutes' => 0,
    ]);

    $cooldownPlaylist = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'status' => Status::Completed,
        'sync_mode' => PlaylistSyncMode::Telegram,
        'telegram_channel_id' => '-1002222222222',
        'telegram_cooldown_minutes' => 10,
        'telegram_last_triggered_at' => now()->subMinutes(3),
    ]);

    $response = $this->postJson('/api/internal/telegram/event', [
        'channel_id' => '-1002222222222',
        'message' => 'Burst update #2',
    ], ['X-Internal-Token' => 'test-internal-telegram-token']);

    $response->assertAccepted()
        ->assertJson([
            'matched' => 2,
            'queued' => 0,
        ]);

    $skipped = collect($response->json('skipped'))->keyBy('playlist_id');
    expect($skipped[$processingPlaylist->id]['reason'])->toBe('already_processing')
        ->and($skipped[$cooldownPlaylist->id]['reason'])->toBe('cooldown');

    Bus::assertNotDispatched(ProcessM3uImport::class);

    // Once cooldown passes, the playlist triggers again
    $cooldownPlaylist->update(['telegram_last_triggered_at' => now()->subMinutes(15)]);

    $this->postJson('/api/internal/telegram/event', [
        'channel_id' => '-1002222222222',
        'message' => 'After cooldown',
    ], ['X-Internal-Token' => 'test-internal-telegram-token'])
        ->assertAccepted()
        ->assertJson(['queued' => 1]);

    Bus::assertDispatched(ProcessM3uImport::class, 1);
});

it('skips CRON refresh for telegram-only playlists while still retrying failed syncs', function () {
    $telegramOnlyDue = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'status' => Status::Completed,
        'sync_mode' => PlaylistSyncMode::Telegram,
        'sync_interval' => '* * * * *',
        'synced' => now()->subHours(2),
    ]);

    $bothModeDue = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'status' => Status::Completed,
        'sync_mode' => PlaylistSyncMode::Both,
        'sync_interval' => '* * * * *',
        'synced' => now()->subHours(2),
    ]);

    $telegramFailedRetry = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'status' => Status::Failed,
        'sync_mode' => PlaylistSyncMode::Telegram,
        'auto_resync_on_failure' => true,
        'auto_resync_retries' => 3,
        'resync_attempt' => 0,
        'updated_at' => now()->subMinutes(30),
    ]);

    $this->artisan('app:refresh-playlist')->assertSuccessful();

    Bus::assertNotDispatched(ProcessM3uImport::class, fn (ProcessM3uImport $job) => $job->playlist->id === $telegramOnlyDue->id);
    Bus::assertDispatched(ProcessM3uImport::class, fn (ProcessM3uImport $job) => $job->playlist->id === $bothModeDue->id);
    Bus::assertDispatched(ProcessM3uImport::class, fn (ProcessM3uImport $job) => $job->playlist->id === $telegramFailedRetry->id);
});

it('encrypts credentials on telegram verify and exposes active channels in bootstrap', function () {
    Http::fake([
        '127.0.0.1:36810/auth/send-code' => Http::response(['phone_code_hash' => 'hash-abc']),
        '127.0.0.1:36810/auth/verify-code' => Http::response([
            'session_string' => 'secret-session-string',
            'account_label' => '@matrix_admin',
        ]),
        '127.0.0.1:36810/channels' => Http::response([
            'channels' => [
                ['id' => '-1005555555555', 'title' => 'Matrix Private Updates', 'is_private' => true],
            ],
        ]),
        '127.0.0.1:36810/subscriptions' => Http::response(['ok' => true, 'listening' => true, 'subscribed_count' => 1]),
        '127.0.0.1:36810/auth/disconnect' => Http::response(['ok' => true]),
    ]);

    $service = app(TelegramListenerService::class);

    $sent = $service->sendCode('123456', 'api-hash-xyz', '+15550109999');
    expect($sent['phone_code_hash'])->toBe('hash-abc');

    $verified = $service->verifyCode('123456', 'api-hash-xyz', '+15550109999', 'hash-abc', '99999');
    expect($verified['account_label'])->toBe('@matrix_admin')
        ->and($verified['channels_count'])->toBe(1)
        ->and($service->isConnected())->toBeTrue();

    $settings = app(GeneralSettings::class);
    expect($settings->telegram_sync_session)->not->toBe('secret-session-string')
        ->and(Crypt::decryptString((string) $settings->telegram_sync_session))->toBe('secret-session-string');

    Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'sync_mode' => PlaylistSyncMode::Telegram,
        'telegram_channel_id' => '-1005555555555',
    ]);

    $this->getJson('/api/internal/telegram/bootstrap', [
        'X-Internal-Token' => 'test-internal-telegram-token',
    ])
        ->assertSuccessful()
        ->assertJson([
            'enabled' => true,
            'api_id' => 123456,
            'api_hash' => 'api-hash-xyz',
            'session_string' => 'secret-session-string',
            'channel_ids' => ['-1005555555555'],
        ]);

    $service->disconnect();
    expect($service->isConnected())->toBeFalse();
});

it('renders sync method options in EditPlaylist and saves telegram settings', function () {
    $settings = app(GeneralSettings::class);
    $settings->telegram_sync_enabled = true;
    $settings->telegram_sync_api_id = Crypt::encryptString('123456');
    $settings->telegram_sync_api_hash = Crypt::encryptString('hash');
    $settings->telegram_sync_session = Crypt::encryptString('session');
    $settings->telegram_sync_channels = [
        ['id' => '-1007777777777', 'title' => 'Provider Matrix Updates', 'is_private' => true],
    ];
    $settings->save();

    Http::fake([
        '127.0.0.1:36810/subscriptions' => Http::response(['ok' => true]),
    ]);

    $playlist = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'sync_mode' => PlaylistSyncMode::Cron,
    ]);

    Livewire::test(EditPlaylist::class, ['record' => $playlist->id])
        ->assertSee('Sync Method')
        ->fillForm([
            'sync_mode' => PlaylistSyncMode::Telegram->value,
            'telegram_channel_id' => '-1007777777777',
            'telegram_cooldown_minutes' => 10,
            'telegram_message_regex' => '^-{5,}|\b\d{1,2}:\d{2}\s*(?:am|pm)\b',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $playlist->refresh();
    expect($playlist->sync_mode)->toBe(PlaylistSyncMode::Telegram)
        ->and($playlist->telegram_channel_id)->toBe('-1007777777777')
        ->and($playlist->telegram_cooldown_minutes)->toBe(10)
        ->and($playlist->telegram_message_regex)->toBe('^-{5,}|\b\d{1,2}:\d{2}\s*(?:am|pm)\b');

    Livewire::test(EditPlaylist::class, ['record' => $playlist->id])
        ->fillForm([
            'telegram_message_regex' => '[invalid(',
        ])
        ->call('save')
        ->assertHasFormErrors(['telegram_message_regex']);
});

it('filters incoming telegram messages by optional playlist regex before syncing', function () {
    $filteredPlaylist = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'sync_mode' => PlaylistSyncMode::Telegram,
        'telegram_channel_id' => '-1003333333333',
        'telegram_cooldown_minutes' => 0,
        'telegram_message_regex' => '^-{5,}|\b\d{1,2}:\d{2}\s*(?:am|pm)\b|\b\d{2}\s*[-:]',
    ]);

    $unfilteredPlaylist = Playlist::factory()->for($this->user)->create([
        'auto_sync' => true,
        'sync_mode' => PlaylistSyncMode::Telegram,
        'telegram_channel_id' => '-1003333333333',
        'telegram_cooldown_minutes' => 5,
        'telegram_message_regex' => null,
    ]);

    // Standard non-matching announcement should skip the filtered playlist without touching its cooldown/preview
    $holidayResponse = $this->postJson('/api/internal/telegram/event', [
        'channel_id' => '-1003333333333',
        'message' => "Dear Family, ❤️\nMay this Christmas fill your home with happiness!",
        'message_id' => '1001',
    ], ['X-Internal-Token' => 'test-internal-telegram-token']);

    $holidayResponse->assertAccepted()
        ->assertJson([
            'channel_id' => '-1003333333333',
            'matched' => 2,
            'queued' => 1,
            'skipped' => [
                [
                    'playlist_id' => $filteredPlaylist->id,
                    'reason' => 'regex_mismatch',
                ],
            ],
        ]);

    Bus::assertDispatched(ProcessM3uImport::class, 1);
    Bus::assertDispatched(ProcessM3uImport::class, fn (ProcessM3uImport $job) => $job->playlist->id === $unfilteredPlaylist->id);
    Bus::assertNotDispatched(ProcessM3uImport::class, fn (ProcessM3uImport $job) => $job->playlist->id === $filteredPlaylist->id);

    $filteredPlaylist->refresh();
    expect($filteredPlaylist->telegram_last_triggered_at)->toBeNull()
        ->and($filteredPlaylist->telegram_last_message_preview)->toBeNull();

    // Format-matching schedule post (dividers + numbered lines + timestamps) triggers the filtered playlist
    $scheduleMessage = "----------------------------------------\nNFL Game Pass 24.12.2026\n----------------------------------------\nNFL Game Pass 01: Houston Texans vs Philadelphia Eagles @ Dec 24 08:15 PM ET";

    $this->postJson('/api/internal/telegram/event', [
        'channel_id' => '-1003333333333',
        'message' => $scheduleMessage,
        'message_id' => '1002',
    ], ['X-Internal-Token' => 'test-internal-telegram-token'])
        ->assertAccepted()
        ->assertJson([
            'matched' => 2,
            'queued' => 1,
        ]);

    $filteredPlaylist->refresh();
    expect($filteredPlaylist->telegram_last_message_preview)
        ->toStartWith('NFL Game Pass 24.12.2026')
        ->not->toContain('-----')
        ->and($filteredPlaylist->telegram_last_matched_text)->not->toBeNull();

    // Different group/channel post using the same timestamp/numbered format also triggers it
    $this->postJson('/api/internal/telegram/event', [
        'channel_id' => '-1003333333333',
        'message' => 'LIVE EVENT 01 - 7:30am Paul v Doumbe',
        'message_id' => '1003',
    ], ['X-Internal-Token' => 'test-internal-telegram-token'])
        ->assertAccepted()
        ->assertJson([
            'matched' => 2,
            'queued' => 1,
        ]);

    Bus::assertDispatched(ProcessM3uImport::class, 3);
    Bus::assertDispatched(ProcessM3uImport::class, fn (ProcessM3uImport $job) => $job->playlist->id === $filteredPlaylist->id);

    $filteredPlaylist->refresh();
    expect($filteredPlaylist->telegram_last_triggered_at)->not->toBeNull()
        ->and($filteredPlaylist->telegram_last_message_preview)->toBe('LIVE EVENT 01 - 7:30am Paul v Doumbe')
        ->and($filteredPlaylist->telegram_last_matched_text)->toBe('01 -');

    $unfilteredPlaylist->refresh();
    expect($unfilteredPlaylist->telegram_last_matched_text)->toBeNull();

    Livewire::test(EditPlaylist::class, ['record' => $filteredPlaylist->id])
        ->assertSee('Sync Status')
        ->assertSee('Last Synced:')
        ->assertSee('Telegram Trigger:')
        ->assertSee('Matched')
        ->assertSee('01 -')
        ->assertSee('Message:')
        ->assertSee('LIVE EVENT 01 - 7:30am Paul v Doumbe');
});
