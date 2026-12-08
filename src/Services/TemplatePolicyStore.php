<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Persistent storage for explicit per-template risk classifications (3.9) and
 * strict OS/hardware compatibility rules (3.10).
 */
class TemplatePolicyStore
{
    public const TABLE = 'semaphore_template_policies';

    private static bool $tableChecked = false;

    public function ensureTable(): bool
    {
        if (self::$tableChecked) {
            return true;
        }
        try {
            if (! Schema::hasTable(self::TABLE)) {
                Schema::create(self::TABLE, static function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedInteger('project_id')->default(0);
                    $table->unsignedInteger('template_id');
                    $table->string('risk_level', 16)->default('low');
                    $table->json('supported_os')->nullable();
                    $table->json('supported_models')->nullable();
                    $table->boolean('require_maintenance')->default(false);
                    $table->boolean('require_backup')->default(false);
                    $table->boolean('require_approval')->default(false);
                    $table->unsignedInteger('max_parallel_hosts')->nullable();
                    $table->timestamps();

                    $table->unique(['project_id', 'template_id'], 'semaphore_tpl_pol_proj_tpl_uq');
                });
            }
            self::$tableChecked = true;

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: semaphore_template_policies table unavailable', ['exception' => get_class($e)]);

            return false;
        }
    }

    /**
     * Load all explicit policies for a project (plus global project_id=0 defaults).
     * Project-specific rows take precedence over global rows.
     *
     * @return array<int,array<string,mixed>> Keyed by template_id
     */
    public function forProject(int $projectId): array
    {
        if (! $this->ensureTable()) {
            return [];
        }
        try {
            $rows = DB::table(self::TABLE)
                ->whereIn('project_id', $projectId > 0 ? [0, $projectId] : [0])
                ->orderBy('project_id')
                ->get();

            $map = [];
            foreach ($rows as $row) {
                $hydrated = $this->hydrate($row);
                $map[$hydrated['template_id']] = $hydrated;
            }

            return $map;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        if (! $this->ensureTable()) {
            return [];
        }
        try {
            $rows = DB::table(self::TABLE)
                ->orderBy('project_id')
                ->orderBy('template_id')
                ->get();

            $out = [];
            foreach ($rows as $row) {
                $out[] = $this->hydrate($row);
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return ?array<string,mixed> */
    public function findForTemplate(int $projectId, int $templateId): ?array
    {
        if ($templateId <= 0 || ! $this->ensureTable()) {
            return null;
        }
        $map = $this->forProject($projectId);

        return $map[$templateId] ?? null;
    }

    /**
     * Upsert a validated policy record.
     *
     * @param array<string,mixed> $policy
     * @return array<string,mixed>
     */
    public function upsert(array $policy): array
    {
        if (! $this->ensureTable()) {
            throw new \RuntimeException('Template policy table is unavailable.');
        }

        $projId = max(0, (int) ($policy['project_id'] ?? 0));
        $tplId = (int) ($policy['template_id'] ?? 0);
        $now = now();

        $payload = [
            'project_id' => $projId,
            'template_id' => $tplId,
            'risk_level' => (string) $policy['risk_level'],
            'supported_os' => json_encode($policy['supported_os'] ?? []),
            'supported_models' => json_encode($policy['supported_models'] ?? []),
            'require_maintenance' => ! empty($policy['require_maintenance']),
            'require_backup' => ! empty($policy['require_backup']),
            'require_approval' => ! empty($policy['require_approval']),
            'max_parallel_hosts' => isset($policy['max_parallel_hosts']) && $policy['max_parallel_hosts'] !== null
                ? (int) $policy['max_parallel_hosts']
                : null,
            'updated_at' => $now,
        ];

        $existing = DB::table(self::TABLE)
            ->where('project_id', $projId)
            ->where('template_id', $tplId)
            ->first();

        if ($existing !== null) {
            DB::table(self::TABLE)->where('id', $existing->id)->update($payload);
        } else {
            $payload['created_at'] = $now;
            DB::table(self::TABLE)->insert($payload);
        }

        return $this->findForTemplate($projId, $tplId) ?? $policy;
    }

    public function delete(int $projectId, int $templateId): bool
    {
        if ($templateId <= 0 || ! $this->ensureTable()) {
            return false;
        }

        return DB::table(self::TABLE)
            ->where('project_id', max(0, $projectId))
            ->where('template_id', $templateId)
            ->delete() > 0;
    }

    /** @return array<string,mixed> */
    private function hydrate(object $row): array
    {
        $os = is_string($row->supported_os ?? null) ? json_decode($row->supported_os, true) : [];
        $models = is_string($row->supported_models ?? null) ? json_decode($row->supported_models, true) : [];

        return [
            'id' => (int) ($row->id ?? 0),
            'project_id' => (int) ($row->project_id ?? 0),
            'template_id' => (int) ($row->template_id ?? 0),
            'risk_level' => (string) ($row->risk_level ?? TemplatePolicyService::RISK_LOW),
            'supported_os' => is_array($os) ? array_values(array_filter(array_map('strval', $os))) : [],
            'supported_models' => is_array($models) ? array_values(array_filter(array_map('strval', $models))) : [],
            'require_maintenance' => ! empty($row->require_maintenance),
            'require_backup' => ! empty($row->require_backup),
            'require_approval' => ! empty($row->require_approval),
            'max_parallel_hosts' => isset($row->max_parallel_hosts) && is_numeric($row->max_parallel_hosts)
                ? (int) $row->max_parallel_hosts
                : null,
        ];
    }
}
