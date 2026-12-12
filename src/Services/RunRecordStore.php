<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Persistent mapping between Semaphore tasks, LibreNMS requesters, authorized
 * target device_ids, and Semaphore-created LibreNMS maintenance schedules.
 *
 * Used for per-task view/log/stop/delete authorization, maintenance window
 * ownership verification, and compensating cleanup tracking.
 */
class RunRecordStore
{
    public const TABLE = 'semaphore_runs';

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
                    $table->string('run_uuid', 36)->nullable();
                    $table->unsignedInteger('instance_id')->nullable();
                    $table->unsignedInteger('project_id');
                    $table->unsignedBigInteger('task_id')->nullable();
                    $table->unsignedInteger('template_id')->default(0);
                    $table->unsignedBigInteger('user_id')->default(0);
                    $table->string('username', 100)->default('');
                    $table->json('device_ids');
                    $table->string('git_ref', 120)->nullable();
                    $table->unsignedBigInteger('maintenance_schedule_id')->nullable();
                    $table->string('change_ticket', 64)->nullable();
                    $table->unsignedBigInteger('approval_id')->nullable();
                    $table->string('approval_state', 24)->default('not_required');
                    $table->string('status', 32)->default('pending');
                    $table->string('validation_state', 24)->default('not_run');
                    $table->string('idempotency_key', 64)->nullable();
                    $table->string('params_hash', 64)->nullable();
                    $table->unsignedInteger('duration_seconds')->nullable();
                    $table->json('before_snapshot')->nullable();
                    $table->json('after_snapshot')->nullable();
                    $table->json('validation_result')->nullable();
                    $table->timestamps();

                    $table->index('run_uuid', 'semaphore_runs_uuid_idx');
                    $table->index('idempotency_key', 'semaphore_runs_idemp_idx');
                    $table->index(['project_id', 'task_id'], 'semaphore_runs_proj_task_idx');
                    $table->index('maintenance_schedule_id', 'semaphore_runs_maint_idx');
                    $table->index('user_id', 'semaphore_runs_user_idx');
                });
            } else {
                // Zero-friction schema upgrade for existing v0.12-v0.19 installations.
                Schema::table(self::TABLE, static function (Blueprint $table): void {
                    foreach (['before_snapshot', 'after_snapshot', 'validation_result', 'device_results', 'oxidized_revisions'] as $jsonCol) {
                        if (! Schema::hasColumn(self::TABLE, $jsonCol)) {
                            $table->json($jsonCol)->nullable();
                        }
                    }
                    if (! Schema::hasColumn(self::TABLE, 'run_uuid')) {
                        $table->string('run_uuid', 36)->nullable();
                    }
                    if (! Schema::hasColumn(self::TABLE, 'instance_id')) {
                        $table->unsignedInteger('instance_id')->nullable();
                    }
                    if (! Schema::hasColumn(self::TABLE, 'git_ref')) {
                        $table->string('git_ref', 120)->nullable();
                    }
                    if (! Schema::hasColumn(self::TABLE, 'change_ticket')) {
                        $table->string('change_ticket', 64)->nullable();
                    }
                    if (! Schema::hasColumn(self::TABLE, 'approval_id')) {
                        $table->unsignedBigInteger('approval_id')->nullable();
                    }
                    if (! Schema::hasColumn(self::TABLE, 'approval_state')) {
                        $table->string('approval_state', 24)->default('not_required');
                    }
                    if (! Schema::hasColumn(self::TABLE, 'validation_state')) {
                        $table->string('validation_state', 24)->default('not_run');
                    }
                    if (! Schema::hasColumn(self::TABLE, 'idempotency_key')) {
                        $table->string('idempotency_key', 64)->nullable();
                    }
                    if (! Schema::hasColumn(self::TABLE, 'params_hash')) {
                        $table->string('params_hash', 64)->nullable();
                    }
                    if (! Schema::hasColumn(self::TABLE, 'duration_seconds')) {
                        $table->unsignedInteger('duration_seconds')->nullable();
                    }
                });
            }
            self::$tableChecked = true;

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: semaphore_runs table unavailable', ['exception' => get_class($e)]);

            return false;
        }
    }

    public static function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Record a pending execution attempt (before calling Semaphore) so maintenance
     * schedule ownership, device scope, reproducibility metadata, and idempotency
     * key are persisted even on ambiguous timeouts.
     *
     * @param list<int> $deviceIds
     * @param array<string,mixed> $meta Optional run_uuid, instance_id, git_ref, change_ticket, approval_id, approval_state, idempotency_key
     */
    public function createPending(
        int $projectId,
        int $templateId,
        int $userId,
        string $username,
        array $deviceIds,
        ?int $maintenanceScheduleId = null,
        array $meta = [],
    ): ?int {
        if (! $this->ensureTable()) {
            return null;
        }
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        $now = now();

        return (int) DB::table(self::TABLE)->insertGetId([
            'run_uuid' => (string) ($meta['run_uuid'] ?? self::generateUuid()),
            'instance_id' => isset($meta['instance_id']) ? (int) $meta['instance_id'] : null,
            'project_id' => $projectId,
            'task_id' => null,
            'template_id' => $templateId,
            'user_id' => $userId,
            'username' => substr($username, 0, 100),
            'device_ids' => json_encode($cleanIds),
            'git_ref' => ! empty($meta['git_ref']) ? substr((string) $meta['git_ref'], 0, 120) : null,
            'maintenance_schedule_id' => $maintenanceScheduleId,
            'change_ticket' => ! empty($meta['change_ticket']) ? substr((string) $meta['change_ticket'], 0, 64) : null,
            'approval_id' => ! empty($meta['approval_id']) ? (int) $meta['approval_id'] : null,
            'approval_state' => substr((string) ($meta['approval_state'] ?? 'not_required'), 0, 24),
            'status' => 'pending',
            'validation_state' => 'not_run',
            'idempotency_key' => ! empty($meta['idempotency_key']) ? substr((string) $meta['idempotency_key'], 0, 64) : null,
            'params_hash' => ! empty($meta['params_hash']) ? substr((string) $meta['params_hash'], 0, 64) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @return ?array<string,mixed> */
    public function findByIdempotencyKey(int $projectId, int $userId, string $key): ?array
    {
        $clean = trim($key);
        if ($clean === '' || ! $this->ensureTable()) {
            return null;
        }
        $row = DB::table(self::TABLE)
            ->where('project_id', $projectId)
            ->where('user_id', $userId)
            ->where('idempotency_key', substr($clean, 0, 64))
            ->whereIn('status', ['pending', 'submitted', 'running', 'success', 'ambiguous_timeout'])
            ->orderByDesc('id')
            ->first();

        return $row !== null ? $this->hydrateRow($row) : null;
    }

    public function markSubmitted(?int $recordId, int $taskId): void
    {
        if ($recordId === null || $recordId <= 0 || ! $this->ensureTable()) {
            return;
        }
        DB::table(self::TABLE)->where('id', $recordId)->update([
            'task_id' => $taskId,
            'status' => 'submitted',
            'updated_at' => now(),
        ]);
    }

    public function markFailedTrigger(?int $recordId, bool $maintenanceCleaned = false): void
    {
        if ($recordId === null || $recordId <= 0 || ! $this->ensureTable()) {
            return;
        }
        $update = ['status' => 'failed_trigger', 'updated_at' => now()];
        if ($maintenanceCleaned) {
            $update['maintenance_schedule_id'] = null;
        }
        DB::table(self::TABLE)->where('id', $recordId)->update($update);
    }

    public function markAmbiguousTimeout(?int $recordId): void
    {
        if ($recordId === null || $recordId <= 0 || ! $this->ensureTable()) {
            return;
        }
        DB::table(self::TABLE)->where('id', $recordId)->update([
            'status' => 'ambiguous_timeout',
            'updated_at' => now(),
        ]);
    }

    public function markTerminalStatus(int $recordId, string $status): void
    {
        if ($recordId <= 0 || ! $this->ensureTable()) {
            return;
        }
        DB::table(self::TABLE)->where('id', $recordId)->update([
            'status' => substr(strtolower(trim($status)), 0, 32),
            'updated_at' => now(),
        ]);
    }

    /** @param array<int,array<string,mixed>> $beforeSnapshot */
    public function saveBeforeSnapshot(?int $recordId, array $beforeSnapshot): void
    {
        if ($recordId === null || $recordId <= 0 || $beforeSnapshot === [] || ! $this->ensureTable()) {
            return;
        }
        try {
            DB::table(self::TABLE)->where('id', $recordId)->update([
                'before_snapshot' => json_encode($beforeSnapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        } catch (\Throwable) {
        }
    }

    /**
     * @param array<int,array<string,mixed>> $afterSnapshot
     * @param array<string,mixed> $validationResult
     */
    public function saveValidation(int $recordId, array $afterSnapshot, array $validationResult): void
    {
        if ($recordId <= 0 || ! $this->ensureTable()) {
            return;
        }
        try {
            $valState = is_string($validationResult['outcome'] ?? null) && $validationResult['outcome'] !== ''
                ? substr($validationResult['outcome'], 0, 32)
                : (! empty($validationResult['passed']) ? 'validation_successful' : 'validation_failed');
            DB::table(self::TABLE)->where('id', $recordId)->update([
                'after_snapshot' => json_encode($afterSnapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'validation_result' => json_encode($validationResult, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'validation_state' => $valState,
                'updated_at' => now(),
            ]);
        } catch (\Throwable) {
        }
    }

    /** @param array<string,mixed> $deviceResults */
    public function saveDeviceResults(int $recordId, array $deviceResults): void
    {
        if ($recordId <= 0 || ! $this->ensureTable()) {
            return;
        }
        try {
            DB::table(self::TABLE)->where('id', $recordId)->update([
                'device_results' => json_encode($deviceResults, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        } catch (\Throwable) {
        }
    }

    /** @param array<string,mixed> $oxidizedRevisions */
    public function saveOxidizedRevisions(int $recordId, array $oxidizedRevisions): void
    {
        if ($recordId <= 0 || ! $this->ensureTable()) {
            return;
        }
        try {
            DB::table(self::TABLE)->where('id', $recordId)->update([
                'oxidized_revisions' => json_encode($oxidizedRevisions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        } catch (\Throwable) {
        }
    }

    /** @return ?array{id:int,project_id:int,task_id:?int,template_id:int,user_id:int,username:string,device_ids:list<int>,maintenance_schedule_id:?int,status:string} */
    public function findByTask(int $projectId, int $taskId): ?array
    {
        if ($projectId <= 0 || $taskId <= 0 || ! $this->ensureTable()) {
            return null;
        }
        $row = DB::table(self::TABLE)
            ->where('project_id', $projectId)
            ->where('task_id', $taskId)
            ->orderByDesc('id')
            ->first();

        return $row !== null ? $this->hydrateRow($row) : null;
    }

    /**
     * Batch-load run records for a set of task IDs in a project (avoids N+1 queries in history).
     *
     * @param list<int> $taskIds
     * @return array<int,array{id:int,project_id:int,task_id:?int,template_id:int,user_id:int,username:string,device_ids:list<int>,maintenance_schedule_id:?int,status:string}>
     */
    public function findManyByTasks(int $projectId, array $taskIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $taskIds), static fn (int $id): bool => $id > 0)));
        if ($projectId <= 0 || $ids === [] || ! $this->ensureTable()) {
            return [];
        }
        $rows = DB::table(self::TABLE)
            ->where('project_id', $projectId)
            ->whereIn('task_id', $ids)
            ->orderBy('id')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $hydrated = $this->hydrateRow($row);
            if ($hydrated['task_id'] !== null) {
                $map[$hydrated['task_id']] = $hydrated;
            }
        }

        return $map;
    }

    /** @return ?array{id:int,project_id:int,task_id:?int,template_id:int,user_id:int,username:string,device_ids:list<int>,maintenance_schedule_id:?int,status:string} */
    public function findByMaintenanceSchedule(int $scheduleId): ?array
    {
        if ($scheduleId <= 0 || ! $this->ensureTable()) {
            return null;
        }
        $row = DB::table(self::TABLE)
            ->where('maintenance_schedule_id', $scheduleId)
            ->orderByDesc('id')
            ->first();

        return $row !== null ? $this->hydrateRow($row) : null;
    }

    /** @return array<string,mixed> */
    private function hydrateRow(object $row): array
    {
        $decoded = is_string($row->device_ids ?? null) ? json_decode($row->device_ids, true) : [];
        $deviceIds = is_array($decoded)
            ? array_values(array_unique(array_filter(array_map('intval', $decoded), static fn (int $id): bool => $id > 0)))
            : [];
        $before = is_string($row->before_snapshot ?? null) ? json_decode($row->before_snapshot, true) : null;
        $after = is_string($row->after_snapshot ?? null) ? json_decode($row->after_snapshot, true) : null;
        $validation = is_string($row->validation_result ?? null) ? json_decode($row->validation_result, true) : null;
        $devResults = is_string($row->device_results ?? null) ? json_decode($row->device_results, true) : null;
        $oxRevs = is_string($row->oxidized_revisions ?? null) ? json_decode($row->oxidized_revisions, true) : null;

        return [
            'id' => (int) ($row->id ?? 0),
            'run_uuid' => isset($row->run_uuid) ? (string) $row->run_uuid : null,
            'instance_id' => isset($row->instance_id) ? (int) $row->instance_id : null,
            'project_id' => (int) ($row->project_id ?? 0),
            'task_id' => isset($row->task_id) ? (int) $row->task_id : null,
            'template_id' => (int) ($row->template_id ?? 0),
            'user_id' => (int) ($row->user_id ?? 0),
            'username' => (string) ($row->username ?? ''),
            'device_ids' => $deviceIds,
            'git_ref' => isset($row->git_ref) ? (string) $row->git_ref : null,
            'maintenance_schedule_id' => isset($row->maintenance_schedule_id) ? (int) $row->maintenance_schedule_id : null,
            'change_ticket' => isset($row->change_ticket) ? (string) $row->change_ticket : null,
            'approval_id' => isset($row->approval_id) ? (int) $row->approval_id : null,
            'approval_state' => (string) ($row->approval_state ?? 'not_required'),
            'status' => (string) ($row->status ?? ''),
            'validation_state' => (string) ($row->validation_state ?? 'not_run'),
            'idempotency_key' => isset($row->idempotency_key) ? (string) $row->idempotency_key : null,
            'params_hash' => isset($row->params_hash) ? (string) $row->params_hash : null,
            'duration_seconds' => isset($row->duration_seconds) ? (int) $row->duration_seconds : null,
            'before_snapshot' => is_array($before) ? $before : null,
            'after_snapshot' => is_array($after) ? $after : null,
            'validation_result' => is_array($validation) ? $validation : null,
            'device_results' => is_array($devResults) ? $devResults : null,
            'oxidized_revisions' => is_array($oxRevs) ? $oxRevs : null,
            'created_at' => (string) ($row->created_at ?? ''),
        ];
    }
}
