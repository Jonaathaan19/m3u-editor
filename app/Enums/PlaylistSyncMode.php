<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum PlaylistSyncMode: string implements HasLabel
{
    case Cron = 'cron';
    case Telegram = 'telegram';
    case Both = 'both';

    public function getLabel(): string
    {
        return match ($this) {
            self::Cron => __('CRON Schedule'),
            self::Telegram => __('Telegram'),
            self::Both => __('Both (Telegram + CRON)'),
        };
    }

    public function usesCron(): bool
    {
        return $this === self::Cron || $this === self::Both;
    }

    public function usesTelegram(): bool
    {
        return $this === self::Telegram || $this === self::Both;
    }
}
