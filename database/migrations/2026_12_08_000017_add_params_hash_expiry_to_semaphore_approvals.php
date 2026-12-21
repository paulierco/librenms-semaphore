<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds params_hash and expires_at columns to semaphore_approvals so approval
 * binding and expiration are persisted and enforced server-side.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('semaphore_approvals')) {
            return;
        }

        Schema::table('semaphore_approvals', static function (Blueprint $table): void {
            if (! Schema::hasColumn('semaphore_approvals', 'params_hash')) {
                $table->string('params_hash', 64)->nullable()->after('payload_json');
            }
            if (! Schema::hasColumn('semaphore_approvals', 'expires_at')) {
                $table->timestamp('expires_at')->nullable()->after('params_hash');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('semaphore_approvals')) {
            return;
        }

        Schema::table('semaphore_approvals', static function (Blueprint $table): void {
            foreach (['expires_at', 'params_hash'] as $col) {
                if (Schema::hasColumn('semaphore_approvals', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
