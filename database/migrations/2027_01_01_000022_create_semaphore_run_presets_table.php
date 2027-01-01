<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semaphore_run_presets')) {
            return;
        }
        Schema::create('semaphore_run_presets', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('project_id')->default(0)->index();
            $table->unsignedInteger('template_id')->index();
            $table->string('name', 120);
            $table->boolean('is_shared')->default(false)->index();
            $table->unsignedBigInteger('user_id')->default(0)->index();
            $table->string('username', 100)->default('');
            $table->string('target_mode', 16)->default('adhoc');
            $table->unsignedBigInteger('group_id')->nullable();
            $table->text('device_ids_json')->nullable();
            $table->text('survey_json')->nullable();
            $table->string('tags', 200)->default('');
            $table->string('skip_tags', 200)->default('');
            $table->string('git_branch', 120)->default('');
            $table->boolean('dry_run')->default(false);
            $table->boolean('diff')->default(false);
            $table->unsignedSmallInteger('maintenance_minutes')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semaphore_run_presets');
    }
};
