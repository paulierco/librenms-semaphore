<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semaphore_firmware_policies')) {
            return;
        }

        Schema::create('semaphore_firmware_policies', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('os', 64);
            $table->string('platform_label', 100)->default('');
            $table->string('model_pattern', 100)->default('*');
            $table->string('approved_version', 80);
            $table->string('min_supported_version', 80)->default('');
            $table->string('image_filename', 180)->default('');
            $table->string('image_sha256', 64)->default('');
            $table->text('cve_notes')->nullable();
            $table->unsignedInteger('upgrade_template_id')->nullable();
            $table->timestamps();

            $table->unique(['os', 'model_pattern'], 'semaphore_fw_os_model_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semaphore_firmware_policies');
    }
};
