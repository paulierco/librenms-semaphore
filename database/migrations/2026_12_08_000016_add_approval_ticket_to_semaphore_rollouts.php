<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds rollout-level change approval, ServiceNow ticket, and plan_hash binding
 * columns to semaphore_rollouts (Phase 1 / v0.37.0).
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('semaphore_rollouts')) {
            return;
        }

        Schema::table('semaphore_rollouts', static function (Blueprint $table): void {
            if (! Schema::hasColumn('semaphore_rollouts', 'approval_id')) {
                $table->unsignedBigInteger('approval_id')->nullable()->after('user_id');
            }
            if (! Schema::hasColumn('semaphore_rollouts', 'change_ticket')) {
                $table->string('change_ticket', 64)->nullable()->after('approval_id');
            }
            if (! Schema::hasColumn('semaphore_rollouts', 'plan_hash')) {
                $table->string('plan_hash', 64)->nullable()->after('change_ticket');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('semaphore_rollouts')) {
            return;
        }

        Schema::table('semaphore_rollouts', static function (Blueprint $table): void {
            foreach (['plan_hash', 'change_ticket', 'approval_id'] as $col) {
                if (Schema::hasColumn('semaphore_rollouts', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
