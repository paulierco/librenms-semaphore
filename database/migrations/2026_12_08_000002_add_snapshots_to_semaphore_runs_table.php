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
            if (! Schema::hasColumn('semaphore_runs', 'before_snapshot')) {
                $table->json('before_snapshot')->nullable()->after('status');
            }
            if (! Schema::hasColumn('semaphore_runs', 'after_snapshot')) {
                $table->json('after_snapshot')->nullable()->after('before_snapshot');
            }
            if (! Schema::hasColumn('semaphore_runs', 'validation_result')) {
                $table->json('validation_result')->nullable()->after('after_snapshot');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('semaphore_runs')) {
            return;
        }

        Schema::table('semaphore_runs', static function (Blueprint $table): void {
            foreach (['validation_result', 'after_snapshot', 'before_snapshot'] as $col) {
                if (Schema::hasColumn('semaphore_runs', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
