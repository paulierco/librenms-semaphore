<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds nullable `last_checked_at` to `semaphore_runs` so the bounded Phase 1
 * scheduler tick round-robins across open runs (least-recently-checked / NULL first)
 * instead of starving newer runs behind long-running jobs or deleted Semaphore tasks.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('semaphore_runs')) {
            return;
        }

        Schema::table('semaphore_runs', static function (Blueprint $table): void {
            if (! Schema::hasColumn('semaphore_runs', 'last_checked_at')) {
                $table->timestamp('last_checked_at')->nullable()->after('finished_at');
            }
        });

        try {
            Schema::table('semaphore_runs', static function (Blueprint $table): void {
                $table->index(['status', 'last_checked_at'], 'semaphore_runs_status_checked_idx');
            });
        } catch (\Throwable) {
            // Index already exists
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('semaphore_runs')) {
            return;
        }

        try {
            Schema::table('semaphore_runs', static function (Blueprint $table): void {
                $table->dropIndex('semaphore_runs_status_checked_idx');
            });
        } catch (\Throwable) {
        }

        Schema::table('semaphore_runs', static function (Blueprint $table): void {
            if (Schema::hasColumn('semaphore_runs', 'last_checked_at')) {
                $table->dropColumn('last_checked_at');
            }
        });
    }
};
