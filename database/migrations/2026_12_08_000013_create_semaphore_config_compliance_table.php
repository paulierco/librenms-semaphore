<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semaphore_config_compliance')) {
            return;
        }

        Schema::create('semaphore_config_compliance', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('device_id');
            $table->string('hostname', 160)->default('');
            $table->string('rule_key', 64);
            $table->string('rule_label', 120)->default('');
            $table->string('status', 24)->default('unknown');
            $table->string('detail', 255)->default('');
            $table->unsignedInteger('remediation_template_id')->nullable();
            $table->unsignedBigInteger('task_id')->nullable();
            $table->timestamp('audited_at')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'rule_key'], 'semaphore_cfg_comp_dev_rule_uq');
            $table->index(['rule_key', 'status'], 'semaphore_cfg_comp_rule_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semaphore_config_compliance');
    }
};
