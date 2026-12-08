<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semaphore_rollouts')) {
            return;
        }

        Schema::create('semaphore_rollouts', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('project_id');
            $table->unsignedInteger('template_id');
            $table->string('template_name', 160)->default('');
            $table->unsignedInteger('rollback_template_id')->nullable();
            $table->string('name', 160);
            $table->unsignedBigInteger('user_id')->default(0);
            $table->string('username', 100)->default('');
            $table->string('status', 32)->default('planned');
            $table->unsignedInteger('current_wave')->default(0);
            $table->unsignedInteger('total_devices')->default(0);
            $table->unsignedInteger('completed_devices')->default(0);
            $table->unsignedInteger('failed_devices')->default(0);
            $table->string('pause_reason', 255)->nullable();
            $table->json('config_json');
            $table->json('waves_json');
            $table->timestamps();

            $table->index(['project_id', 'status'], 'semaphore_rollouts_proj_status_idx');
            $table->index('user_id', 'semaphore_rollouts_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semaphore_rollouts');
    }
};
