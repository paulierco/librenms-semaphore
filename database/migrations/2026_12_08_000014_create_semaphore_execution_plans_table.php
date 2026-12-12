<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semaphore_execution_plans')) {
            return;
        }

        Schema::create('semaphore_execution_plans', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('plan_uuid', 36)->unique('semaphore_exec_plans_uuid_uq');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('project_id');
            $table->unsignedInteger('template_id');
            $table->unsignedBigInteger('approval_id')->nullable();
            $table->string('change_ticket', 64)->nullable();
            $table->string('created_by', 100)->default('');
            $table->string('plan_hash', 64);
            $table->string('status', 24)->default('frozen');
            $table->json('snapshot_json');
            $table->timestamps();

            $table->index(['project_id', 'template_id'], 'semaphore_exec_plans_proj_tpl_idx');
            $table->index('approval_id', 'semaphore_exec_plans_approval_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semaphore_execution_plans');
    }
};
