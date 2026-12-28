<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds rollout-level approval binding columns (`approval_type`, `plan_hash`,
 * `rollout_id`) to `semaphore_approvals` so multi-wave rollouts claim a single
 * rollout-bound approval (`approved` -> `in_use` -> `executed`) without replay.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('semaphore_approvals')) {
            return;
        }

        Schema::table('semaphore_approvals', static function (Blueprint $table): void {
            if (! Schema::hasColumn('semaphore_approvals', 'approval_type')) {
                $table->string('approval_type', 16)->default('single')->after('status');
            }
            if (! Schema::hasColumn('semaphore_approvals', 'plan_hash')) {
                $table->string('plan_hash', 64)->nullable()->after('params_hash');
            }
            if (! Schema::hasColumn('semaphore_approvals', 'rollout_id')) {
                $table->unsignedBigInteger('rollout_id')->nullable()->after('task_id');
            }
        });

        try {
            Schema::table('semaphore_approvals', static function (Blueprint $table): void {
                $table->index('rollout_id', 'semaphore_approvals_rollout_idx');
            });
        } catch (\Throwable) {
            // Index already exists
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('semaphore_approvals')) {
            return;
        }

        try {
            Schema::table('semaphore_approvals', static function (Blueprint $table): void {
                $table->dropIndex('semaphore_approvals_rollout_idx');
            });
        } catch (\Throwable) {
        }

        Schema::table('semaphore_approvals', static function (Blueprint $table): void {
            foreach (['rollout_id', 'plan_hash', 'approval_type'] as $col) {
                if (Schema::hasColumn('semaphore_approvals', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
