<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ensures semaphore_runs has all expected columns and indexes (including a unique
 * idempotency key constraint) regardless of whether tables were previously created
 * by an earlier migration or runtime helper (#20).
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('semaphore_runs')) {
            return;
        }

        Schema::table('semaphore_runs', static function (Blueprint $table): void {
            if (! Schema::hasColumn('semaphore_runs', 'device_results')) {
                $table->longText('device_results')->nullable();
            }
            if (! Schema::hasColumn('semaphore_runs', 'oxidized_revisions')) {
                $table->longText('oxidized_revisions')->nullable();
            }
            if (! Schema::hasColumn('semaphore_runs', 'run_uuid')) {
                $table->string('run_uuid', 64)->nullable();
            }
            if (! Schema::hasColumn('semaphore_runs', 'idempotency_key')) {
                $table->string('idempotency_key', 128)->nullable();
            }
        });

        try {
            Schema::table('semaphore_runs', static function (Blueprint $table): void {
                $table->index('run_uuid', 'semaphore_runs_run_uuid_idx');
            });
        } catch (\Throwable) {
            // Index already exists
        }

        try {
            Schema::table('semaphore_runs', static function (Blueprint $table): void {
                $table->unique(['project_id', 'user_id', 'idempotency_key'], 'semaphore_runs_idemp_uniq');
            });
        } catch (\Throwable) {
            // Unique index already exists or legacy duplicates present
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('semaphore_runs')) {
            return;
        }
        try {
            Schema::table('semaphore_runs', static function (Blueprint $table): void {
                $table->dropUnique('semaphore_runs_idemp_uniq');
            });
        } catch (\Throwable) {
        }
        try {
            Schema::table('semaphore_runs', static function (Blueprint $table): void {
                $table->dropIndex('semaphore_runs_run_uuid_idx');
            });
        } catch (\Throwable) {
        }
    }
};
