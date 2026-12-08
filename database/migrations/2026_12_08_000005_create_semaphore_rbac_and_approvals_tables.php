<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('semaphore_rbac_roles')) {
            Schema::create('semaphore_rbac_roles', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id')->unique();
                $table->string('username', 100)->default('');
                $table->string('role', 24)->default('noc'); // noc, engineer, senior, admin
                $table->json('scope_json')->nullable();      // allowed_projects, allowed_groups, allowed_os, allowed_locations, max_risk
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('semaphore_approvals')) {
            Schema::create('semaphore_approvals', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedInteger('project_id');
                $table->unsignedInteger('template_id');
                $table->string('template_name', 160)->default('');
                $table->string('risk_level', 16)->default('high');
                $table->string('change_ticket', 64)->nullable();
                $table->unsignedBigInteger('requester_user_id')->default(0);
                $table->string('requester_username', 100)->default('');
                $table->unsignedInteger('required_approvals')->default(1);
                $table->json('approvals_json')->nullable();
                $table->string('status', 24)->default('pending'); // pending, approved, rejected, executed
                $table->string('target_summary', 255)->default('');
                $table->json('payload_json')->nullable();
                $table->string('decision_note', 255)->nullable();
                $table->unsignedBigInteger('task_id')->nullable();
                $table->timestamps();

                $table->index(['project_id', 'status'], 'semaphore_approvals_proj_status_idx');
                $table->index('requester_user_id', 'semaphore_approvals_req_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('semaphore_approvals');
        Schema::dropIfExists('semaphore_rbac_roles');
    }
};
