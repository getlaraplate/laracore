<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string INDEX_NAME = 'notifications_unread_idx';

    public function up(): void
    {
        if (Schema::hasIndex('notifications', self::INDEX_NAME)) {
            return;
        }

        Schema::table('notifications', static function (Blueprint $table): void {
            $table->index(['notifiable_type', 'notifiable_id', 'read_at', 'created_at'], self::INDEX_NAME);
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('notifications', self::INDEX_NAME)) {
            return;
        }

        Schema::table('notifications', static function (Blueprint $table): void {
            $table->dropIndex(self::INDEX_NAME);
        });
    }
};
