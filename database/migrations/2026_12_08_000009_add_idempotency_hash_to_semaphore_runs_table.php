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
            if (! Schema::hasColumn('semaphore_runs', 'params_hash')) {
                $table->string('params_hash', 64)->nullable()->after('idempotency_key');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('semaphore_runs')) {
            return;
        }

        Schema::table('semaphore_runs', static function (Blueprint $table): void {
            if (Schema::hasColumn('semaphore_runs', 'params_hash')) {
                $table->dropColumn('params_hash');
            }
        });
    }
};
