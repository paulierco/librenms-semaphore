<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds nullable dry_run, finished_at, and rollout_id columns plus validation/status
 * indexes to semaphore_runs so the scheduled post-run validation tick can track
 * non-dry-run single/group runs, wait for fresh LibreNMS polls, and skip older
 * (NULL dry_run) and rollout runs without table scans.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('semaphore_runs')) {
            return;
        }

        Schema::table('semaphore_runs', static function (Blueprint $table): void {
            if (! Schema::hasColumn('semaphore_runs', 'dry_run')) {
                $table->boolean('dry_run')->nullable()->after('device_ids');
            }
            if (! Schema::hasColumn('semaphore_runs', 'rollout_id')) {
                $table->unsignedBigInteger('rollout_id')->nullable()->after('approval_id');
            }
            if (! Schema::hasColumn('semaphore_runs', 'finished_at')) {
                $table->timestamp('finished_at')->nullable()->after('status');
            }
        });

        try {
            Schema::table('semaphore_runs', static function (Blueprint $table): void {
                $table->index(['validation_state', 'status'], 'semaphore_runs_val_status_idx');
            });
        } catch (\Throwable) {
            // Index already exists
        }

        try {
            Schema::table('semaphore_runs', static function (Blueprint $table): void {
                $table->index(['status', 'dry_run'], 'semaphore_runs_status_dry_idx');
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
                $table->dropIndex('semaphore_runs_val_status_idx');
            });
        } catch (\Throwable) {
        }

        try {
            Schema::table('semaphore_runs', static function (Blueprint $table): void {
                $table->dropIndex('semaphore_runs_status_dry_idx');
            });
        } catch (\Throwable) {
        }

        Schema::table('semaphore_runs', static function (Blueprint $table): void {
            foreach (['finished_at', 'rollout_id', 'dry_run'] as $col) {
                if (Schema::hasColumn('semaphore_runs', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
