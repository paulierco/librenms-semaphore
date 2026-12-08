<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('semaphore_runs')) {
            return;
        }

        Schema::table('semaphore_runs', static function (Blueprint $table): void {
            if (! Schema::hasColumn('semaphore_runs', 'device_results')) {
                $table->json('device_results')->nullable();
            }
            if (! Schema::hasColumn('semaphore_runs', 'oxidized_revisions')) {
                $table->json('oxidized_revisions')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('semaphore_runs')) {
            return;
        }

        Schema::table('semaphore_runs', static function (Blueprint $table): void {
            foreach (['device_results', 'oxidized_revisions'] as $col) {
                if (Schema::hasColumn('semaphore_runs', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
