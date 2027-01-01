<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semaphore_notifications')) {
            return;
        }

        Schema::create('semaphore_notifications', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('event', 64)->index();
            $table->string('channel', 32);
            $table->string('status', 32)->default('pending')->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts')->default(4);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->longText('payload_json');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semaphore_notifications');
    }
};
