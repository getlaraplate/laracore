<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owns the personal access tokens table: Sanctum's columns plus `allowed_cidrs`.
 *
 * Sanctum only publishes its migration, so an application can already hold the table, without the column. The
 * table is created when missing and completed when the column is missing; a complete table is left alone.
 */
return new class() extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            Schema::create('personal_access_tokens', static function (Blueprint $table): void {
                $table->id();
                $table->morphs('tokenable');
                $table->string('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->json('allowed_cidrs')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
            });

            return;
        }

        if (! Schema::hasColumn('personal_access_tokens', 'allowed_cidrs')) {
            Schema::table('personal_access_tokens', static function (Blueprint $table): void {
                $table->json('allowed_cidrs')->nullable()->after('abilities');
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * Only the column Laraplate adds is removed. The table may be Sanctum's or the application's, and this file
     * cannot tell afterwards whether it created it, so a rollback never drops the table or its rows.
     */
    public function down(): void
    {
        if (Schema::hasColumn('personal_access_tokens', 'allowed_cidrs')) {
            Schema::table('personal_access_tokens', static function (Blueprint $table): void {
                $table->dropColumn('allowed_cidrs');
            });
        }
    }
};
