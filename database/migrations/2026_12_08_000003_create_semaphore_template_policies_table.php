<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semaphore_template_policies')) {
            return;
        }

        Schema::create('semaphore_template_policies', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('project_id')->default(0);
            $table->unsignedInteger('template_id');
            $table->string('risk_level', 16)->default('low');
            $table->json('supported_os')->nullable();
            $table->json('supported_models')->nullable();
            $table->boolean('require_maintenance')->default(false);
            $table->boolean('require_backup')->default(false);
            $table->boolean('require_approval')->default(false);
            $table->unsignedInteger('max_parallel_hosts')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'template_id'], 'semaphore_tpl_pol_proj_tpl_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semaphore_template_policies');
    }
};
