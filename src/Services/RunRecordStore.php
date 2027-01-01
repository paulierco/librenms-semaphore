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

    /** Special terminal/error statuses that must never be overwritten by terminal polling or validation ticks. */
    public const PROTECTED_STATUSES = [
        'limit_violation',
        'ambiguous_timeout',
        'failed_trigger',
    ];

    private static bool $tableChecked = false;

    public static function resetTableCheckCache(): void
    {
        self::$tableChecked = false;
    }

    public function ensureTable(): bool
    {
        if (self::$tableChecked) {
            return true;
        }
        try {
            if (! Schema::hasTable(self::TABLE)) {
                Log::warning('Semaphore plugin: table missing — run php artisan migrate', ['table' => self::TABLE]);

                return false;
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
        $dryRun = array_key_exists('dry_run', $meta) && $meta['dry_run'] !== null
            ? (bool) $meta['dry_run']
            : null;
        $rolloutId = ! empty($meta['rollout_id']) ? (int) $meta['rollout_id'] : null;

        $surveyJson = null;
        if (array_key_exists('survey', $meta) && is_array($meta['survey'])) {
            $surveyJson = json_encode($meta['survey'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } elseif (array_key_exists('survey_json', $meta) && is_string($meta['survey_json'])) {
            $surveyJson = $meta['survey_json'];
        }
        $tags = isset($meta['tags']) && is_string($meta['tags']) && trim($meta['tags']) !== ''
            ? substr(trim($meta['tags']), 0, 255)
            : null;
        $skipTags = isset($meta['skip_tags']) && is_string($meta['skip_tags']) && trim($meta['skip_tags']) !== ''
            ? substr(trim($meta['skip_tags']), 0, 255)
            : null;
        $diff = array_key_exists('diff', $meta) && $meta['diff'] !== null
            ? (bool) $meta['diff']
            : null;

        return (int) DB::table(self::TABLE)->insertGetId([
            'run_uuid' => (string) ($meta['run_uuid'] ?? self::generateUuid()),
            'instance_id' => isset($meta['instance_id']) ? (int) $meta['instance_id'] : null,
            'project_id' => $projectId,
            'task_id' => null,
            'template_id' => $templateId,
            'user_id' => $userId,
            'username' => substr($username, 0, 100),
            'device_ids' => json_encode($cleanIds),
            'dry_run' => $dryRun,
            'git_ref' => ! empty($meta['git_ref']) ? substr((string) $meta['git_ref'], 0, 120) : null,
            'survey_json' => $surveyJson,
            'tags' => $tags,
            'skip_tags' => $skipTags,
            'diff' => $diff,
            'maintenance_schedule_id' => $maintenanceScheduleId,
            'change_ticket' => ! empty($meta['change_ticket']) ? substr((string) $meta['change_ticket'], 0, 64) : null,
            'approval_id' => ! empty($meta['approval_id']) ? (int) $meta['approval_id'] : null,
            'rollout_id' => $rolloutId,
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

    public function markTerminalStatus(int $recordId, string $status, ?string $finishedAt = null): bool
    {
        if ($recordId <= 0 || ! $this->ensureTable()) {
            return false;
        }
        $cleanStatus = substr(strtolower(trim($status)), 0, 32);
        if ($cleanStatus === '' || in_array($cleanStatus, self::PROTECTED_STATUSES, true)) {
            return false;
        }
        $update = [
            'status' => $cleanStatus,
            'updated_at' => now(),
        ];
        if ($finishedAt !== null && trim($finishedAt) !== '') {
            $update['finished_at'] = trim($finishedAt);
        }

        $affected = DB::table(self::TABLE)
            ->where('id', $recordId)
            ->whereNotIn('status', self::PROTECTED_STATUSES)
            ->update($update);

        return $affected > 0;
    }

    /**
     * Transition a run's validation_state from 'not_run' to 'validation_pending'.
     * Idempotent: will not clobber already-completed validations or protected statuses.
     */
    public function markValidationPending(int $recordId): bool
    {
        if ($recordId <= 0 || ! $this->ensureTable()) {
            return false;
        }

        $affected = DB::table(self::TABLE)
            ->where('id', $recordId)
            ->where('validation_state', 'not_run')
            ->whereNotIn('status', self::PROTECTED_STATUSES)
            ->update([
                'validation_state' => DeviceStateSnapshotService::OUTCOME_VALIDATION_PENDING,
                'updated_at' => now(),
            ]);

        return $affected > 0;
    }

    /**
     * Round-robin bounded batch of open (submitted/running) non-dry-run, non-rollout runs
     * created within the last 24h that may have reached a terminal state while no browser
     * was open. Orders unchecked (`last_checked_at IS NULL`) first, then least-recently
     * checked, then oldest `id` so long-running jobs or 404 tasks never starve newer runs.
     *
     * @return list<array<string,mixed>>
     */
    public function findOpenNonRolloutRuns(int $limit = 10, ?string $minCreatedAt = null): array
    {
        if (! $this->ensureTable()) {
            return [];
        }

        $query = DB::table(self::TABLE)
            ->whereIn('status', ['submitted', 'running'])
            ->whereNotNull('task_id')
            ->where('dry_run', false)
            ->whereNull('rollout_id')
            ->where(static function ($q): void {
                $q->whereNull('idempotency_key')
                    ->orWhere('idempotency_key', 'not like', 'rollout-%');
            });

        if ($minCreatedAt !== null && trim($minCreatedAt) !== '') {
            $query->where('created_at', '>=', trim($minCreatedAt));
        }

        $rows = $query
            ->orderByRaw('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END ASC')
            ->orderBy('last_checked_at', 'asc')
            ->orderBy('id', 'asc')
            ->limit(max(1, min(50, $limit)))
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateRow($row);
        }

        return $out;
    }

    /**
     * Bounded list of open (submitted/running) non-dry-run, non-rollout runs older than the
     * 24h polling cutoff so the scheduler can log abandonment once and stop polling them.
     *
     * @return list<array<string,mixed>>
     */
    public function findExpiredOpenNonRolloutRuns(string $cutoffCreatedAt, int $limit = 20): array
    {
        if (! $this->ensureTable() || trim($cutoffCreatedAt) === '') {
            return [];
        }

        $rows = DB::table(self::TABLE)
            ->whereIn('status', ['submitted', 'running'])
            ->whereNotNull('task_id')
            ->where('dry_run', false)
            ->whereNull('rollout_id')
            ->where(static function ($q): void {
                $q->whereNull('idempotency_key')
                    ->orWhere('idempotency_key', 'not like', 'rollout-%');
            })
            ->where('created_at', '<', trim($cutoffCreatedAt))
            ->orderByRaw('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END ASC')
            ->orderBy('last_checked_at', 'asc')
            ->orderBy('id', 'asc')
            ->limit(max(1, min(50, $limit)))
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateRow($row);
        }

        return $out;
    }

    /** Record the timestamp of the last Phase 1 scheduler check on a run. */
    public function touchLastCheckedAt(int $recordId, ?string $checkedAt = null): void
    {
        if ($recordId <= 0 || ! $this->ensureTable()) {
            return;
        }
        $ts = ($checkedAt !== null && trim($checkedAt) !== '')
            ? trim($checkedAt)
            : date('Y-m-d H:i:s');
        try {
            DB::table(self::TABLE)->where('id', $recordId)->update([
                'last_checked_at' => $ts,
            ]);
        } catch (\Throwable) {
        }
    }

    /**
     * Oldest-first bounded batch of non-dry-run, non-rollout runs waiting for post-run
     * LibreNMS fresh-poll validation.
     *
     * @return list<array<string,mixed>>
     */
    public function findPendingValidations(int $limit = 20): array
    {
        if (! $this->ensureTable()) {
            return [];
        }

        $rows = DB::table(self::TABLE)
            ->where('validation_state', DeviceStateSnapshotService::OUTCOME_VALIDATION_PENDING)
            ->where('dry_run', false)
            ->whereNotIn('status', self::PROTECTED_STATUSES)
            ->whereNull('rollout_id')
            ->where(static function ($q): void {
                $q->whereNull('idempotency_key')
                    ->orWhere('idempotency_key', 'not like', 'rollout-%');
            })
            ->orderBy('id', 'asc')
            ->limit(max(1, min(50, $limit)))
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateRow($row);
        }

        return $out;
    }

    /**
     * Attach compact validation_state metadata from a batched findManyByTasks() map
     * onto a list of normalized Semaphore task rows (zero extra queries).
     *
     * @param list<array<string,mixed>> $tasks
     * @param array<int,array<string,mixed>> $runMap
     * @return list<array<string,mixed>>
     */
    public static function attachValidationMeta(array $tasks, array $runMap): array
    {
        foreach ($tasks as $idx => $task) {
            $tid = (int) ($task['id'] ?? 0);
            $run = ($tid > 0 && isset($runMap[$tid])) ? $runMap[$tid] : null;
            $valState = $run !== null ? (string) ($run['validation_state'] ?? 'not_run') : 'not_run';
            $tasks[$idx]['validation_state'] = $valState;
            $badge = DeviceStateSnapshotService::validationBadge($valState);
            $tasks[$idx]['validation_badge'] = $badge;
        }

        return $tasks;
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
                ? substr($validationResult['outcome'], 0, 24)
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

    /**
     * Return the latest recorded run per device for a project.
     *
     * @return array<int,array{task_id:int,template_id:int,status:string,created_at:string}>
     */
    public function latestForDevices(int $projectId, int $limit = 500): array
    {
        if ($projectId <= 0 || ! $this->ensureTable()) {
            return [];
        }

        $rows = DB::table(self::TABLE)
            ->where('project_id', $projectId)
            ->whereNotNull('task_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, min(5000, $limit)))
            ->get(['task_id', 'template_id', 'status', 'device_ids', 'created_at']);

        $latest = [];
        foreach ($rows as $row) {
            $taskId = (int) ($row->task_id ?? 0);
            if ($taskId <= 0) {
                continue;
            }
            $ids = is_string($row->device_ids ?? null) ? json_decode($row->device_ids, true) : [];
            if (! is_array($ids)) {
                continue;
            }
            foreach ($ids as $id) {
                $id = (int) $id;
                if ($id <= 0 || isset($latest[$id])) {
                    continue;
                }
                $latest[$id] = [
                    'task_id' => $taskId,
                    'template_id' => (int) ($row->template_id ?? 0),
                    'status' => (string) ($row->status ?? ''),
                    'created_at' => (string) ($row->created_at ?? ''),
                ];
            }
        }

        return $latest;
    }

    /** @return ?array<string,mixed> */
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
     * @return array<int,array<string,mixed>>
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

    /** @return ?array<string,mixed> */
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
        $surveyRaw = property_exists($row, 'survey_json') && is_string($row->survey_json)
            ? json_decode($row->survey_json, true)
            : null;
        $surveyHasSecret = is_array($surveyRaw) && ! empty($surveyRaw['__has_secret']);
        $survey = is_array($surveyRaw) && ! $surveyHasSecret ? $surveyRaw : (is_array($surveyRaw) ? [] : null);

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
            'dry_run' => property_exists($row, 'dry_run') && $row->dry_run !== null ? (bool) $row->dry_run : null,
            'git_ref' => isset($row->git_ref) ? (string) $row->git_ref : null,
            'survey' => $survey,
            'survey_has_secret' => $surveyHasSecret,
            'tags' => isset($row->tags) && $row->tags !== '' ? (string) $row->tags : null,
            'skip_tags' => isset($row->skip_tags) && $row->skip_tags !== '' ? (string) $row->skip_tags : null,
            'diff' => property_exists($row, 'diff') && $row->diff !== null ? (bool) $row->diff : null,
            'maintenance_schedule_id' => isset($row->maintenance_schedule_id) ? (int) $row->maintenance_schedule_id : null,
            'change_ticket' => isset($row->change_ticket) ? (string) $row->change_ticket : null,
            'approval_id' => isset($row->approval_id) ? (int) $row->approval_id : null,
            'rollout_id' => isset($row->rollout_id) ? (int) $row->rollout_id : null,
            'approval_state' => (string) ($row->approval_state ?? 'not_required'),
            'status' => (string) ($row->status ?? ''),
            'finished_at' => isset($row->finished_at) && trim((string) $row->finished_at) !== '' ? (string) $row->finished_at : null,
            'last_checked_at' => isset($row->last_checked_at) && trim((string) $row->last_checked_at) !== '' ? (string) $row->last_checked_at : null,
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
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }
}
