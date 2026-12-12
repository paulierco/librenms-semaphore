<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/**
 * Immutable Execution Plan Service (Section 2.2 #6):
 * Freezes a versioned, SHA-256 hashed snapshot of an approved change before execution:
 *   - Selected devices
 *   - Inventory
 *   - Playbook version
 *   - Git commit
 *   - Template configuration
 *   - Non-secret variables (secrets stripped)
 *   - Deployment waves
 *   - Approval information
 *   - Maintenance window
 *
 * Before execution, verifies that no material element has changed since approval;
 * any drift invalidates the plan and requires re-validation and re-approval.
 */
class ImmutablePlanService
{
    public const TABLE = 'semaphore_execution_plans';

    public const MATERIAL_FIELDS = [
        'selected_devices',
        'inventory',
        'playbook_version',
        'git_commit',
        'template_config',
        'non_secret_vars',
        'deployment_waves',
        'approval_info',
        'maintenance_window',
    ];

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
                    $table->string('plan_uuid', 36)->unique('semaphore_exec_plans_uuid_uq');
                    $table->unsignedInteger('version')->default(1);
                    $table->unsignedInteger('project_id');
                    $table->unsignedInteger('template_id');
                    $table->unsignedBigInteger('approval_id')->nullable();
                    $table->string('change_ticket', 64)->nullable();
                    $table->string('created_by', 100)->default('');
                    $table->string('plan_hash', 64);
                    $table->string('status', 24)->default('frozen');
                    $table->json('snapshot_json');
                    $table->timestamps();

                    $table->index(['project_id', 'template_id'], 'semaphore_exec_plans_proj_tpl_idx');
                    $table->index('approval_id', 'semaphore_exec_plans_approval_idx');
                });
            }
            self::$tableChecked = true;

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: semaphore_execution_plans table unavailable', ['exception' => get_class($e)]);

            return false;
        }
    }

    /**
     * Build a canonical, deterministic snapshot of all 9 material change elements
     * (stripping secret variables) and compute its SHA-256 integrity hash.
     *
     * @param array<string,mixed> $spec
     * @param list<string> $secretKeys
     * @return array{snapshot:array<string,mixed>,plan_hash:string}
     */
    public static function buildCanonicalSnapshot(array $spec, array $secretKeys = []): array
    {
        $devices = is_array($spec['selected_devices'] ?? null) ? $spec['selected_devices'] : [];
        if ($devices === []) {
            throw new InvalidArgumentException('Immutable execution plan requires at least one selected device.');
        }
        $normDevices = array_values(array_unique(array_map('intval', $devices)));
        sort($normDevices);

        $secretMap = array_fill_keys(array_map('strtolower', $secretKeys), true);
        $rawVars = is_array($spec['non_secret_vars'] ?? null) ? $spec['non_secret_vars'] : [];
        $cleanVars = [];
        foreach ($rawVars as $k => $v) {
            $kl = strtolower((string) $k);
            if (isset($secretMap[$kl]) || preg_match('/(pass|secret|token|key|priv)/i', $kl)) {
                continue;
            }
            $cleanVars[(string) $k] = $v;
        }
        ksort($cleanVars);

        $snapshot = [
            'selected_devices' => $normDevices,
            'inventory' => self::normalizeRecursive($spec['inventory'] ?? null),
            'playbook_version' => trim((string) ($spec['playbook_version'] ?? '')),
            'git_commit' => trim((string) ($spec['git_commit'] ?? '')),
            'template_config' => self::normalizeRecursive($spec['template_config'] ?? []),
            'non_secret_vars' => self::normalizeRecursive($cleanVars),
            'deployment_waves' => self::normalizeRecursive($spec['deployment_waves'] ?? []),
            'approval_info' => self::normalizeRecursive($spec['approval_info'] ?? []),
            'maintenance_window' => self::normalizeRecursive($spec['maintenance_window'] ?? []),
        ];

        $hash = hash('sha256', (string) json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return [
            'snapshot' => $snapshot,
            'plan_hash' => $hash,
        ];
    }

    /**
     * Verify that no material element changed between the approved frozen plan and
     * the current pre-execution specification.
     *
     * @param array{snapshot:array<string,mixed>,plan_hash:string} $frozenPlan
     * @param array<string,mixed> $currentSpec
     * @param list<string> $secretKeys
     * @return array{
     *   valid:bool,
     *   reapproval_required:bool,
     *   changed_fields:list<string>,
     *   expected_hash:string,
     *   actual_hash:string,
     *   reason:string
     * }
     */
    public static function verifyIntegrity(array $frozenPlan, array $currentSpec, array $secretKeys = []): array
    {
        $expectedHash = (string) ($frozenPlan['plan_hash'] ?? '');
        $expectedSnap = is_array($frozenPlan['snapshot'] ?? null) ? $frozenPlan['snapshot'] : [];
        $current = self::buildCanonicalSnapshot($currentSpec, $secretKeys);
        $actualHash = $current['plan_hash'];
        $actualSnap = $current['snapshot'];

        $changed = [];
        foreach (self::MATERIAL_FIELDS as $field) {
            if (json_encode($expectedSnap[$field] ?? null) !== json_encode($actualSnap[$field] ?? null)) {
                $changed[] = $field;
            }
        }

        $valid = ($expectedHash !== '' && hash_equals($expectedHash, $actualHash) && $changed === []);

        return [
            'valid' => $valid,
            'reapproval_required' => ! $valid,
            'changed_fields' => $changed,
            'expected_hash' => $expectedHash,
            'actual_hash' => $actualHash,
            'reason' => $valid
                ? 'Execution plan matches approved immutable snapshot.'
                : 'Material plan drift detected ('.implode(', ', $changed ?: ['hash_mismatch']).') — re-validation and re-approval required.',
        ];
    }

    /**
     * Persist a new frozen immutable execution plan record.
     *
     * @param array<string,mixed> $spec
     * @param list<string> $secretKeys
     * @return array<string,mixed>
     */
    public function freeze(int $projectId, int $templateId, string $username, array $spec, array $secretKeys = []): array
    {
        if (! $this->ensureTable()) {
            throw new RuntimeException('Execution plans table is unavailable.');
        }

        $built = self::buildCanonicalSnapshot($spec, $secretKeys);
        $approvalId = ! empty($spec['approval_info']['approval_id']) ? (int) $spec['approval_info']['approval_id'] : null;
        $changeTicket = ! empty($spec['approval_info']['change_ticket']) ? substr((string) $spec['approval_info']['change_ticket'], 0, 64) : null;
        $prevVersion = (int) (DB::table(self::TABLE)
            ->where('project_id', $projectId)
            ->where('template_id', $templateId)
            ->max('version') ?? 0);

        $uuid = RunRecordStore::generateUuid();
        $now = now();
        $id = (int) DB::table(self::TABLE)->insertGetId([
            'plan_uuid' => $uuid,
            'version' => $prevVersion + 1,
            'project_id' => $projectId,
            'template_id' => $templateId,
            'approval_id' => $approvalId,
            'change_ticket' => $changeTicket,
            'created_by' => substr($username, 0, 100),
            'plan_hash' => $built['plan_hash'],
            'status' => 'frozen',
            'snapshot_json' => json_encode($built['snapshot'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->find($id) ?? [
            'id' => $id,
            'plan_uuid' => $uuid,
            'version' => $prevVersion + 1,
            'plan_hash' => $built['plan_hash'],
            'status' => 'frozen',
            'snapshot' => $built['snapshot'],
        ];
    }

    /** @return ?array<string,mixed> */
    public function find(int $id): ?array
    {
        if ($id <= 0 || ! $this->ensureTable()) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('id', $id)->first();

        return $row !== null ? $this->hydrate($row) : null;
    }

    /** @return list<array<string,mixed>> */
    public function recent(?int $projectId = null, int $limit = 25): array
    {
        if (! $this->ensureTable()) {
            return [];
        }
        $q = DB::table(self::TABLE)->orderByDesc('id')->limit(max(1, min(100, $limit)));
        if ($projectId !== null && $projectId > 0) {
            $q->where('project_id', $projectId);
        }
        $out = [];
        foreach ($q->get() as $r) {
            $out[] = $this->hydrate($r);
        }

        return $out;
    }

    private static function normalizeRecursive(mixed $val): mixed
    {
        if (! is_array($val)) {
            return $val;
        }
        $isAssoc = array_keys($val) !== range(0, count($val) - 1);
        if ($isAssoc) {
            ksort($val);
        }
        foreach ($val as $k => $v) {
            $val[$k] = self::normalizeRecursive($v);
        }

        return $val;
    }

    /** @return array<string,mixed> */
    private function hydrate(object $row): array
    {
        $snap = is_string($row->snapshot_json ?? null) ? json_decode($row->snapshot_json, true) : [];

        return [
            'id' => (int) ($row->id ?? 0),
            'plan_uuid' => (string) ($row->plan_uuid ?? ''),
            'version' => (int) ($row->version ?? 1),
            'project_id' => (int) ($row->project_id ?? 0),
            'template_id' => (int) ($row->template_id ?? 0),
            'approval_id' => isset($row->approval_id) ? (int) $row->approval_id : null,
            'change_ticket' => isset($row->change_ticket) ? (string) $row->change_ticket : null,
            'created_by' => (string) ($row->created_by ?? ''),
            'plan_hash' => (string) ($row->plan_hash ?? ''),
            'status' => (string) ($row->status ?? 'frozen'),
            'snapshot' => is_array($snap) ? $snap : [],
            'created_at' => (string) ($row->created_at ?? ''),
        ];
    }
}
