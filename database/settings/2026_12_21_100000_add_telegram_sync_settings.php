<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $defaults = [
            'general.telegram_sync_enabled' => false,
            'general.telegram_sync_api_id' => null,
            'general.telegram_sync_api_hash' => null,
            'general.telegram_sync_phone' => null,
            'general.telegram_sync_session' => null,
            'general.telegram_sync_account_label' => null,
            'general.telegram_sync_connected_at' => null,
            'general.telegram_sync_channels' => [],
        ];

        foreach ($defaults as $key => $default) {
            if (! $this->migrator->exists($key)) {
                $this->migrator->add($key, $default);
            }
        }
    }
};
