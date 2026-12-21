<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('playlists', function (Blueprint $table) {
            $table->string('sync_mode', 20)->default('cron')->after('auto_sync');
            $table->string('telegram_channel_id', 64)->nullable()->after('sync_mode');
            $table->string('telegram_channel_name')->nullable()->after('telegram_channel_id');
            $table->unsignedInteger('telegram_cooldown_minutes')->default(5)->after('telegram_channel_name');
            $table->timestamp('telegram_last_triggered_at')->nullable()->after('telegram_cooldown_minutes');
            $table->string('telegram_last_message_preview')->nullable()->after('telegram_last_triggered_at');
        });
    }

    public function down(): void
    {
        Schema::table('playlists', function (Blueprint $table) {
            $table->dropColumn([
                'sync_mode',
                'telegram_channel_id',
                'telegram_channel_name',
                'telegram_cooldown_minutes',
                'telegram_last_triggered_at',
                'telegram_last_message_preview',
            ]);
        });
    }
};
