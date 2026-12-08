<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('semaphore_runs')) {
            return;
        }

        Schema::table('semaphore_runs', static function (Blueprint $table): void {
            if (! Schema::hasColumn('semaphore_runs', 'run_uuid')) {
                $table->string('run_uuid', 36)->nullable()->after('id');
                $table->index('run_uuid', 'semaphore_runs_uuid_idx');
            }
            if (! Schema::hasColumn('semaphore_runs', 'instance_id')) {
                $table->unsignedInteger('instance_id')->nullable()->after('run_uuid');
            }
            if (! Schema::hasColumn('semaphore_runs', 'git_ref')) {
                $table->string('git_ref', 120)->nullable()->after('device_ids');
            }
            if (! Schema::hasColumn('semaphore_runs', 'change_ticket')) {
                $table->string('change_ticket', 64)->nullable()->after('maintenance_schedule_id');
            }
            if (! Schema::hasColumn('semaphore_runs', 'approval_id')) {
                $table->unsignedBigInteger('approval_id')->nullable()->after('change_ticket');
            }
            if (! Schema::hasColumn('semaphore_runs', 'approval_state')) {
                $table->string('approval_state', 24)->default('not_required')->after('approval_id');
            }
            if (! Schema::hasColumn('semaphore_runs', 'validation_state')) {
                $table->string('validation_state', 24)->default('not_run')->after('status');
            }
            if (! Schema::hasColumn('semaphore_runs', 'idempotency_key')) {
                $table->string('idempotency_key', 64)->nullable()->after('validation_state');
                $table->index('idempotency_key', 'semaphore_runs_idemp_idx');
            }
            if (! Schema::hasColumn('semaphore_runs', 'duration_seconds')) {
                $table->unsignedInteger('duration_seconds')->nullable()->after('idempotency_key');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('semaphore_runs')) {
            return;
        }

        Schema::table('semaphore_runs', static function (Blueprint $table): void {
            foreach (['duration_seconds', 'idempotency_key', 'validation_state', 'approval_state', 'approval_id', 'change_ticket', 'git_ref', 'instance_id', 'run_uuid'] as $col) {
                if (Schema::hasColumn('semaphore_runs', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
