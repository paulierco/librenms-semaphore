<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semaphore_device_locks')) {
            return;
        }

        Schema::create('semaphore_device_locks', static function (Blueprint $table): void {
            $table->unsignedBigInteger('device_id')->primary();
            $table->string('owner', 64);
            $table->unsignedBigInteger('expires_at');
            $table->index('expires_at', 'semaphore_dev_locks_exp_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semaphore_device_locks');
    }
};
