<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finding A1:
 *  - Adds nullable `survey_json`, `tags`, `skip_tags`, and `diff` to `semaphore_runs`
 *    so `retryFailed` can faithfully replay original execution parameters (and refuse
 *    legacy NULL rows instead of silently falling back to defaults).
 *  - Adds nullable `confirmed_by` and `confirmed_at` to `semaphore_rollouts` so typed
 *    confirmation captured once at rollout creation is verified on every wave & rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('semaphore_runs')) {
            Schema::table('semaphore_runs', static function (Blueprint $table): void {
                if (! Schema::hasColumn('semaphore_runs', 'survey_json')) {
                    $table->text('survey_json')->nullable()->after('git_ref');
                }
                if (! Schema::hasColumn('semaphore_runs', 'tags')) {
                    $table->string('tags', 255)->nullable()->after('survey_json');
                }
                if (! Schema::hasColumn('semaphore_runs', 'skip_tags')) {
                    $table->string('skip_tags', 255)->nullable()->after('tags');
                }
                if (! Schema::hasColumn('semaphore_runs', 'diff')) {
                    $table->boolean('diff')->nullable()->after('skip_tags');
                }
            });
        }

        if (Schema::hasTable('semaphore_rollouts')) {
            Schema::table('semaphore_rollouts', static function (Blueprint $table): void {
                if (! Schema::hasColumn('semaphore_rollouts', 'confirmed_by')) {
                    $table->string('confirmed_by', 100)->nullable()->after('username');
                }
                if (! Schema::hasColumn('semaphore_rollouts', 'confirmed_at')) {
                    $table->timestamp('confirmed_at')->nullable()->after('confirmed_by');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('semaphore_runs')) {
            Schema::table('semaphore_runs', static function (Blueprint $table): void {
                foreach (['diff', 'skip_tags', 'tags', 'survey_json'] as $col) {
                    if (Schema::hasColumn('semaphore_runs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('semaphore_rollouts')) {
            Schema::table('semaphore_rollouts', static function (Blueprint $table): void {
                foreach (['confirmed_at', 'confirmed_by'] as $col) {
                    if (Schema::hasColumn('semaphore_rollouts', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
