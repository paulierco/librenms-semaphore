<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semaphore_site_calendars')) {
            return;
        }

        Schema::create('semaphore_site_calendars', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('location_pattern', 120)->unique('semaphore_site_cal_loc_uq');
            $table->string('timezone', 64)->default('UTC');
            $table->string('allowed_days', 64)->default('Mon,Tue,Wed,Thu,Fri,Sat,Sun');
            $table->unsignedTinyInteger('allowed_start_hour')->default(0);
            $table->unsignedTinyInteger('allowed_end_hour')->default(24);
            $table->json('blackout_periods')->nullable();
            $table->unsignedInteger('max_concurrent_devices')->default(0);
            $table->unsignedInteger('max_concurrent_locations')->default(0);
            $table->boolean('critical_infrastructure')->default(false);
            $table->string('notes', 255)->default('');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semaphore_site_calendars');
    }
};
