<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semaphore_runs')) {
            return;
        }

        Schema::create('semaphore_runs', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('project_id');
            $table->unsignedBigInteger('task_id')->nullable();
            $table->unsignedInteger('template_id')->default(0);
            $table->unsignedBigInteger('user_id')->default(0);
            $table->string('username', 100)->default('');
            $table->json('device_ids');
            $table->unsignedBigInteger('maintenance_schedule_id')->nullable();
            $table->string('status', 32)->default('pending');
            $table->timestamps();

            $table->index(['project_id', 'task_id'], 'semaphore_runs_proj_task_idx');
            $table->index('maintenance_schedule_id', 'semaphore_runs_maint_idx');
            $table->index('user_id', 'semaphore_runs_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semaphore_runs');
    }
};
