<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use App\Models\Device;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Orchestrates automatic post-run LibreNMS "Change impact" validation for normal
 * (non-dry-run, non-rollout) runs:
 *
 *  1. Shared terminal finalization (`finalizeTerminalRun`): marks run terminal
 *     (never overwriting limit_violation / ambiguous_timeout / failed_trigger),
 *     records `finished_at` from Semaphore's task end time (fallback: now),
 *     releases DeviceLockService leases, and queues `validation_pending` when
 *     eligible. Reused by both `SemaphoreTaskController` and the scheduled tick.
 *  2. Bounded background tick (`tick`):
 *     - Phase 1 (capped API calls, oldest first): detects closed-browser runs
 *       that finished in Semaphore and runs `finalizeTerminalRun`.
 *     - Phase 2 (capped total runs per tick, oldest first): checks `validation_pending`
 *       runs, runs `DeviceStateSnapshotService::compareSnapshots()` once every target
 *       device has `last_polled > finished_at`, or marks `validation_inconclusive`
 *       after `SEMAPHORE_VALIDATION_TIMEOUT_MINUTES` (default 30 min).
 *
 * Validation is strictly reporting-only and never blocks or fails a job.
 */
final class PostRunValidationService
{
    public const MAX_RUNS_PER_TICK = 20;
    public const MAX_SEMAPHORE_API_CALLS_PER_TICK = 10;
    public const MAX_OPEN_RUN_AGE_SECONDS = 86400;
    public const EXPIRED_RECHECK_INTERVAL_SECONDS = 3600;

    private static ?bool $hasLastPingColumn = null;

    private readonly OxidizedService $oxidized;

    public static function resetSchemaCache(): void
    {
        self::$hasLastPingColumn = null;
    }

    public function __construct(
        private readonly RunRecordStore $runs,
        private readonly DeviceLockService $locks,
        private readonly DeviceStateSnapshotService $snapshots,
        private readonly ?TaskService $tasks = null,
        ?OxidizedService $oxidized = null,
    ) {
        $this->oxidized = $oxidized ?? new OxidizedService();
    }

    /**
     * Resolve `finished_at` as a DB timestamp string from Semaphore's `end` field,
     * falling back to `$nowTs` (or current time) only if missing/unparseable.
     */
    public static function resolveFinishedAt(?string $taskEnd, ?int $nowTs = null): string
    {
        $ts = null;
        if ($taskEnd !== null && trim($taskEnd) !== '') {
            $parsed = strtotime(trim($taskEnd));
            if ($parsed !== false && $parsed > 0) {
                $ts = $parsed;
            }
        }
        $effective = $ts ?? ($nowTs ?? time());

        return date('Y-m-d H:i:s', $effective);
    }

    /** @param array<string,mixed> $runRec */
    public static function isProtectedStatus(array $runRec): bool
    {
        $st = strtolower(trim((string) ($runRec['status'] ?? '')));

        return in_array($st, RunRecordStore::PROTECTED_STATUSES, true);
    }

    /** @param array<string,mixed> $runRec */
    public static function isRolloutRun(array $runRec): bool
    {
        if (! empty($runRec['rollout_id'])) {
            return true;
        }
        $idemp = trim((string) ($runRec['idempotency_key'] ?? ''));

        return $idemp !== '' && str_starts_with($idemp, 'rollout-');
    }

    /**
     * Determine whether a run record is eligible for automatic post-run validation.
     * Dry runs (`dry_run === true`), older pre-migration runs (`dry_run === null`),
     * rollout waves, and protected statuses are never auto-validated.
     *
     * @param array<string,mixed> $runRec
     */
    public static function isEligibleForAutoValidation(array $runRec): bool
    {
        if (function_exists('config') && ! (bool) config('semaphore.auto_validation', true)) {
            return false;
        }
        if (self::isProtectedStatus($runRec)) {
            return false;
        }
        if (($runRec['dry_run'] ?? null) !== false) {
            return false;
        }
        if (self::isRolloutRun($runRec)) {
            return false;
        }
        if (empty($runRec['device_ids']) || ! is_array($runRec['device_ids'])) {
            return false;
        }
        if (empty($runRec['before_snapshot']) || ! is_array($runRec['before_snapshot'])) {
            return false;
        }

        return ($runRec['validation_state'] ?? 'not_run') === 'not_run';
    }

    /**
     * Shared terminal finalization path called by both `SemaphoreTaskController`
     * (`show` / `stop`) and the background scheduler tick.
     *
     * - Never overwrites `limit_violation`, `ambiguous_timeout`, or `failed_trigger`.
     * - Sets `finished_at` from Semaphore's `end` timestamp (falling back to now).
     * - Releases the run's DeviceLockService leases (`release(device_ids, run_uuid)`).
     * - Queues `validation_pending` when eligible (non-dry-run, non-rollout, has snapshot).
     *
     * @param array<string,mixed> $runRec
     * @return array{transitioned:bool,lockReleased:bool,validationQueued:bool,finishedAt:?string}
     */
    public function finalizeTerminalRun(
        array $runRec,
        string $terminalStatus,
        ?string $taskEnd = null,
        ?int $nowTs = null,
        bool $allowOxidizedTrigger = true,
    ): array {
        $recordId = (int) ($runRec['id'] ?? 0);
        if ($recordId <= 0) {
            return [
                'transitioned' => false,
                'lockReleased' => false,
                'validationQueued' => false,
                'finishedAt' => null,
            ];
        }

        // Protected statuses (`limit_violation`, `ambiguous_timeout`, `failed_trigger`) keep
        // their status and validation_state untouched, but still release device locks once
        // the task reaches a terminal state or is stopped via show()/stop().
        if (self::isProtectedStatus($runRec)) {
            $lockReleased = false;
            if (! empty($runRec['run_uuid']) && ! empty($runRec['device_ids']) && is_array($runRec['device_ids'])) {
                $this->locks->release($runRec['device_ids'], (string) $runRec['run_uuid']);
                $lockReleased = true;
            }

            return [
                'transitioned' => false,
                'lockReleased' => $lockReleased,
                'validationQueued' => false,
                'finishedAt' => null,
            ];
        }

        $currentStatus = strtolower(trim((string) ($runRec['status'] ?? '')));
        $alreadyFinalized = SemaphorePolicy::isTerminalStatus($currentStatus) && ! empty($runRec['finished_at']);

        $finishedAt = ! empty($runRec['finished_at']) && is_string($runRec['finished_at'])
            ? $runRec['finished_at']
            : self::resolveFinishedAt($taskEnd, $nowTs);

        $transitioned = $alreadyFinalized
            ? false
            : $this->runs->markTerminalStatus($recordId, $terminalStatus, $finishedAt);

        $lockReleased = false;
        if (! $alreadyFinalized && ! empty($runRec['run_uuid']) && ! empty($runRec['device_ids']) && is_array($runRec['device_ids'])) {
            $this->locks->release($runRec['device_ids'], (string) $runRec['run_uuid']);
            $lockReleased = true;
        }

        $validationQueued = false;
        $validationQueued = false;
        if (self::isEligibleForAutoValidation($runRec)) {
            $validationQueued = $this->runs->markValidationPending($recordId);
            if ($validationQueued && $allowOxidizedTrigger) {
                $this->maybeTriggerPostChangeOxidizedBackup($runRec);
            }
        }

        if ($transitioned && in_array(strtolower($terminalStatus), ['error', 'failed', 'stopped'], true)) {
            NotificationService::queueEvent('run_failed', [
                'template' => (string) ($runRec['template_name'] ?? ('Template #'.(int) ($runRec['template_id'] ?? 0))),
                'targets' => $this->extractRunTargetHostnames($runRec),
                'actor' => (string) ($runRec['username'] ?? ''),
                'status' => strtolower($terminalStatus),
                'url' => ! empty($runRec['task_id']) ? '/plugin/semaphore#task-'.(int) $runRec['task_id'] : '/plugin/semaphore',
                'detail' => "Run ended with status '{$terminalStatus}'.",
            ]);
        }

        return [
            'transitioned' => $transitioned,
            'lockReleased' => $lockReleased,
            'validationQueued' => $validationQueued,
            'finishedAt' => $finishedAt,
        ];
    }

    /**
     * Immediately capture after-state and persist validation for a run (used by manual "Re-validate now").
     *
     * @param array<string,mixed> $runRec
     * @return array{validation:array<string,mixed>,oxidizedRevisions:array<string,mixed>}
     */
    public function validateRunNow(
        array $runRec,
        ?string $expectedFirmware = null,
        string $actor = 'user',
        bool $allowOxidizedTrigger = true,
    ): array {
        $recordId = (int) ($runRec['id'] ?? 0);
        $deviceIds = is_array($runRec['device_ids'] ?? null) ? $runRec['device_ids'] : [];
        $before = is_array($runRec['before_snapshot'] ?? null) ? $runRec['before_snapshot'] : [];

        $devices = $this->loadDevices($deviceIds);
        $after = $this->snapshots->captureForDevices($devices);

        $thresholds = [];
        if ($expectedFirmware !== null && trim($expectedFirmware) !== '') {
            $thresholds['expectedFirmware'] = trim($expectedFirmware);
        }
        if (! empty($runRec['finished_at']) && is_string($runRec['finished_at'])) {
            $thresholds['finishedAt'] = $runRec['finished_at'];
        }

        $diff = DeviceStateSnapshotService::compareSnapshots($before, $after, $thresholds);
        $this->runs->saveValidation($recordId, $after, $diff);

        $revs = $this->syncOxidizedPostChange($runRec, $devices, $actor, $allowOxidizedTrigger);

        return [
            'validation' => $diff,
            'oxidizedRevisions' => $revs,
        ];
    }

    /**
     * Bounded scheduled tick (designed for every-minute `semaphore:rollout-tick`):
     *   - Phase 1: check up to MAX_SEMAPHORE_API_CALLS_PER_TICK oldest open non-dry-run
     *     non-rollout runs in Semaphore; finalize any that reached a terminal state.
     *   - Phase 2: evaluate up to remaining MAX_RUNS_PER_TICK oldest `validation_pending`
     *     runs; complete once every device has `last_polled > finished_at`, or mark
     *     `validation_inconclusive` once timeout elapses.
     *
     * Safe in `read_only_mode` (only reads Semaphore/LibreNMS and records validation/lock
     * release; skips external Oxidized backup triggers when read-only).
     *
     * @return array{
     *   reconciled:int,
     *   apiCalls:int,
     *   checkedPending:int,
     *   validated:int,
     *   inconclusive:int,
     *   stillPending:int,
     *   errors:list<string>
     * }
     */
    public function tick(?int $nowTs = null): array
    {
        $summary = [
            'reconciled' => 0,
            'apiCalls' => 0,
            'checkedPending' => 0,
            'validated' => 0,
            'inconclusive' => 0,
            'stillPending' => 0,
            'errors' => [],
        ];

        if (function_exists('config') && ! (bool) config('semaphore.auto_validation', true)) {
            return $summary;
        }

        $now = $nowTs ?? time();
        $nowStr = date('Y-m-d H:i:s', $now);
        $openCutoff = date('Y-m-d H:i:s', $now - self::MAX_OPEN_RUN_AGE_SECONDS);
        $readOnly = function_exists('config') && (bool) config('semaphore.read_only_mode', false);
        $processed = 0;

        // Expired (>24h) open runs: verify with Semaphore before taking any destructive action.
        //   - 404 => mark terminal 'lost' and release locks
        //   - terminal status => normal finalizeTerminalRun()
        //   - still running/waiting => leave run and locks untouched (log once)
        //   - unreachable / 5xx / error => change nothing this tick
        if ($this->tasks !== null) {
            foreach ($this->runs->findExpiredOpenNonRolloutRuns($openCutoff, self::MAX_RUNS_PER_TICK) as $exp) {
                if ($summary['apiCalls'] >= self::MAX_SEMAPHORE_API_CALLS_PER_TICK) {
                    break;
                }
                $expId = (int) ($exp['id'] ?? 0);
                $createdTs = ! empty($exp['created_at']) ? strtotime((string) $exp['created_at']) : false;
                $lastCheckedTs = ! empty($exp['last_checked_at']) ? strtotime((string) $exp['last_checked_at']) : false;
                $alreadyLogged = ($createdTs !== false && $lastCheckedTs !== false && ($lastCheckedTs - $createdTs) >= self::MAX_OPEN_RUN_AGE_SECONDS);
                $recentlyChecked = ($lastCheckedTs !== false && ($now - $lastCheckedTs) < self::EXPIRED_RECHECK_INTERVAL_SECONDS);
                // Re-check >24h open runs at most once per hour; NEVER permanently skip them
                // (including legacy runs whose last_checked_at is already >24h after created_at).
                if ($recentlyChecked) {
                    continue;
                }
                $expTaskId = (int) ($exp['task_id'] ?? 0);
                $expProjectId = (int) ($exp['project_id'] ?? 0);
                if ($expTaskId <= 0 || $expProjectId <= 0) {
                    continue;
                }
                $summary['apiCalls']++;
                try {
                    $meta = $this->tasks->taskMetadata($expTaskId, $expProjectId);
                    $status = strtolower(trim((string) ($meta['status'] ?? 'running')));
                    if (SemaphorePolicy::isTerminalStatus($status)) {
                        $end = is_string($meta['end'] ?? null) ? $meta['end'] : null;
                        $res = $this->finalizeTerminalRun($exp, $status, $end, $now, ! $readOnly);
                        if ($res['transitioned']) {
                            $summary['reconciled']++;
                        }
                        $this->runs->touchLastCheckedAt($expId, $nowStr);
                    } else {
                        if (! $alreadyLogged) {
                            Log::warning('Semaphore post-run tick: open run older than 24h is still active in Semaphore; leaving run and locks untouched', [
                                'run_id' => $expId,
                                'task_id' => $expTaskId,
                                'project_id' => $expProjectId,
                                'status' => $status,
                            ]);
                        }
                        $this->runs->touchLastCheckedAt($expId, $nowStr);
                    }
                } catch (\LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreHttpException $e) {
                    if ($e->statusCode === 404) {
                        Log::warning('Semaphore post-run tick: marking open run older than 24h as lost (Semaphore returned 404)', [
                            'run_id' => $expId,
                            'task_id' => $expTaskId,
                            'project_id' => $expProjectId,
                            'created_at' => $exp['created_at'] ?? null,
                        ]);
                        $this->runs->markTerminalStatus($expId, 'lost', $nowStr);
                        if (! empty($exp['run_uuid']) && ! empty($exp['device_ids']) && is_array($exp['device_ids'])) {
                            $this->locks->release($exp['device_ids'], (string) $exp['run_uuid']);
                        }
                        $this->runs->touchLastCheckedAt($expId, $nowStr);
                        NotificationService::queueEvent('run_lost', [
                            'template' => (string) ($exp['template_name'] ?? ('Template #'.(int) ($exp['template_id'] ?? 0))),
                            'targets' => $this->extractRunTargetHostnames($exp),
                            'actor' => 'scheduler',
                            'status' => 'lost',
                            'url' => '/plugin/semaphore#task-'.$expTaskId,
                            'detail' => "Open run older than 24h returned 404 from Semaphore and was marked lost.",
                        ]);
                    } else {
                        // Non-404 HTTP error (e.g. 5xx): change nothing this tick.
                        $summary['errors'][] = "Expired task #{$expTaskId}: {$e->getMessage()}";
                    }
                } catch (\Throwable $e) {
                    // Semaphore unreachable / network error: change nothing this tick.
                    $summary['errors'][] = "Expired task #{$expTaskId}: {$e->getMessage()}";
                }
            }
        }

        // Phase 1: Detect closed-browser non-dry-run runs that finished in Semaphore
        if ($this->tasks !== null) {

            $openRuns = $this->runs->findOpenNonRolloutRuns(self::MAX_SEMAPHORE_API_CALLS_PER_TICK, $openCutoff);
            foreach ($openRuns as $run) {
                if ($processed >= self::MAX_RUNS_PER_TICK || $summary['apiCalls'] >= self::MAX_SEMAPHORE_API_CALLS_PER_TICK) {
                    break;
                }
                if (self::isProtectedStatus($run) || self::isRolloutRun($run) || ($run['dry_run'] ?? null) !== false) {
                    continue;
                }
                $taskId = (int) ($run['task_id'] ?? 0);
                $projectId = (int) ($run['project_id'] ?? 0);
                if ($taskId <= 0 || $projectId <= 0) {
                    continue;
                }
                $summary['apiCalls']++;
                $this->runs->touchLastCheckedAt((int) $run['id'], $nowStr);
                try {
                    $meta = $this->tasks->taskMetadata($taskId, $projectId);
                    $status = strtolower(trim((string) ($meta['status'] ?? 'running')));
                    if (SemaphorePolicy::isTerminalStatus($status)) {
                        $end = is_string($meta['end'] ?? null) ? $meta['end'] : null;
                        $res = $this->finalizeTerminalRun($run, $status, $end, $now, ! $readOnly);
                        if ($res['transitioned']) {
                            $summary['reconciled']++;
                        }
                        $processed++;
                    }
                } catch (\Throwable $e) {
                    $summary['errors'][] = "Run #{$run['id']} (task #{$taskId}): {$e->getMessage()}";
                    Log::warning('Semaphore post-run tick: failed to query Semaphore task metadata', [
                        'run_id' => $run['id'],
                        'task_id' => $taskId,
                        'exception' => get_class($e),
                    ]);
                }
            }
        }

        // Phase 2: Evaluate validation_pending runs up to the remaining per-tick cap
        $remaining = max(0, self::MAX_RUNS_PER_TICK - $processed);
        if ($remaining === 0) {
            return $summary;
        }

        $timeoutMinutes = function_exists('config')
            ? max(5, min(180, (int) config('semaphore.validation_timeout_minutes', 30)))
            : 30;
        $timeoutSeconds = $timeoutMinutes * 60;

        $pendingRuns = $this->runs->findPendingValidations($remaining);
        foreach ($pendingRuns as $run) {
            $summary['checkedPending']++;
            try {
                $outcome = $this->evaluatePendingRun($run, $now, $timeoutSeconds, $timeoutMinutes);
                if ($outcome === 'validated') {
                    $summary['validated']++;
                } elseif ($outcome === 'inconclusive') {
                    $summary['inconclusive']++;
                } else {
                    $summary['stillPending']++;
                }
            } catch (\Throwable $e) {
                $summary['errors'][] = "Validation run #{$run['id']}: {$e->getMessage()}";
                Log::warning('Semaphore post-run validation failed for pending run', [
                    'run_id' => $run['id'],
                    'exception' => get_class($e),
                ]);
            }
        }

        return $summary;
    }

    /**
     * Evaluate a single `validation_pending` run against current LibreNMS device poll state.
     *
     * @param array<string,mixed> $run
     * @return 'validated'|'inconclusive'|'pending'
     */
    private function evaluatePendingRun(array $run, int $nowTs, int $timeoutSeconds, int $timeoutMinutes): string
    {
        $recordId = (int) ($run['id'] ?? 0);
        $deviceIds = is_array($run['device_ids'] ?? null) ? $run['device_ids'] : [];
        $before = is_array($run['before_snapshot'] ?? null) ? $run['before_snapshot'] : [];
        if ($recordId <= 0 || $deviceIds === [] || $before === []) {
            return 'pending';
        }

        $finishedRaw = (string) ($run['finished_at'] ?? $run['updated_at'] ?? $run['created_at'] ?? '');
        $finishedTs = $finishedRaw !== '' ? strtotime($finishedRaw) : false;
        if ($finishedTs === false || $finishedTs <= 0) {
            $finishedTs = $nowTs;
        }

        $devices = $this->loadDevices($deviceIds);
        $freshCheck = DeviceStateSnapshotService::checkDevicesFreshlyPolled($deviceIds, $devices, $finishedTs);

        if ($freshCheck['allFresh']) {
            $after = $this->snapshots->captureForDevices($devices);
            $diff = DeviceStateSnapshotService::compareSnapshots($before, $after, ['finishedAt' => $finishedTs]);
            $this->runs->saveValidation($recordId, $after, $diff);
            // Read-only Oxidized revision/diff check (never triggers backups here)
            $this->syncOxidizedPostChange($run, $devices, 'scheduler', false);
            if (strtolower((string) ($diff['verdict'] ?? '')) === 'failed' || ($diff['outcome'] ?? '') === DeviceStateSnapshotService::OUTCOME_VALIDATION_FAILED) {
                NotificationService::queueEvent('change_impact_failed', [
                    'template' => (string) ($run['template_name'] ?? ('Template #'.(int) ($run['template_id'] ?? 0))),
                    'targets' => $this->extractRunTargetHostnames($run),
                    'actor' => 'scheduler',
                    'status' => 'failed',
                    'url' => ! empty($run['task_id']) ? '/plugin/semaphore#task-'.(int) $run['task_id'] : '/plugin/semaphore',
                    'detail' => (string) ($diff['failureReason'] ?? 'Post-run LibreNMS validation failed.'),
                ]);
            }

            return 'validated';
        }

        if (($nowTs - $finishedTs) >= $timeoutSeconds) {
            $after = $this->snapshots->captureForDevices($devices);
            $diff = DeviceStateSnapshotService::compareSnapshots($before, $after, ['finishedAt' => $finishedTs]);

            if ($freshCheck['unreachableHostnames'] !== []) {
                // Separate devices that were ALREADY down before the run (inconclusive) from
                // devices that became unreachable during/after the change (failed).
                $alreadyDownBefore = [];
                $newlyUnreachable = [];
                $beforeByHost = [];
                foreach ($before as $bDevId => $bSnap) {
                    if (is_array($bSnap)) {
                        $bHost = trim((string) ($bSnap['hostname'] ?? '')) ?: "device-{$bDevId}";
                        $beforeByHost[$bHost] = $bSnap;
                    }
                }
                foreach ($freshCheck['unreachableHostnames'] as $hn) {
                    if (isset($beforeByHost[$hn]) && empty($beforeByHost[$hn]['snmp_reachable'])) {
                        $alreadyDownBefore[] = $hn;
                    } else {
                        $newlyUnreachable[] = $hn;
                    }
                }

                if ($newlyUnreachable !== []) {
                    $diff['outcome'] = DeviceStateSnapshotService::OUTCOME_VALIDATION_FAILED;
                    $diff['verdict'] = 'failed';
                    $diff['passed'] = false;
                    $diff['failureReason'] = 'Unreachable after change: '.implode(', ', $newlyUnreachable);
                    $diff['unreachableDevices'] = $newlyUnreachable;
                    if ($alreadyDownBefore !== []) {
                        $diff['alreadyUnreachableDevices'] = $alreadyDownBefore;
                    }
                    if ($freshCheck['staleHostnames'] !== []) {
                        $diff['staleDevices'] = $freshCheck['staleHostnames'];
                    }
                    $this->runs->saveValidation($recordId, $after, $diff);
                    $this->syncOxidizedPostChange($run, $devices, 'scheduler', false);
                    NotificationService::queueEvent('change_impact_failed', [
                        'template' => (string) ($run['template_name'] ?? ('Template #'.(int) ($run['template_id'] ?? 0))),
                        'targets' => $newlyUnreachable,
                        'actor' => 'scheduler',
                        'status' => 'failed',
                        'url' => ! empty($run['task_id']) ? '/plugin/semaphore#task-'.(int) $run['task_id'] : '/plugin/semaphore',
                        'detail' => $diff['failureReason'],
                    ]);

                    return 'validated';
                }

                $diff['outcome'] = DeviceStateSnapshotService::OUTCOME_VALIDATION_INCONCLUSIVE;
                $diff['verdict'] = 'inconclusive';
                $diff['passed'] = false;
                $diff['inconclusiveReason'] = 'Device was already unreachable before the change: '.implode(', ', $alreadyDownBefore);
                $diff['alreadyUnreachableDevices'] = $alreadyDownBefore;
                if ($freshCheck['staleHostnames'] !== []) {
                    $diff['staleDevices'] = $freshCheck['staleHostnames'];
                }
                $this->runs->saveValidation($recordId, $after, $diff);
                $this->syncOxidizedPostChange($run, $devices, 'scheduler', false);

                return 'inconclusive';
            }

            // All non-fresh devices are up (status=1) but have not been freshly polled -> inconclusive
            $diff['outcome'] = DeviceStateSnapshotService::OUTCOME_VALIDATION_INCONCLUSIVE;
            $diff['verdict'] = 'inconclusive';
            $diff['passed'] = false;
            $diff['inconclusiveReason'] = "Inconclusive – no fresh poll within {$timeoutMinutes} min";
            $diff['staleDevices'] = $freshCheck['staleHostnames'];
            $this->runs->saveValidation($recordId, $after, $diff);
            $this->syncOxidizedPostChange($run, $devices, 'scheduler', false);

            return 'inconclusive';
        }

        return 'pending';
    }

    /**
     * Load LibreNMS Device models in one batched query (zero N+1), guarding optional `last_ping`.
     *
     * @param list<int> $deviceIds
     * @return iterable<object>
     */
    private function loadDevices(array $deviceIds): iterable
    {
        if ($deviceIds === [] || ! class_exists(Device::class)) {
            return [];
        }

        if (self::$hasLastPingColumn === null) {
            try {
                self::$hasLastPingColumn = class_exists(Schema::class) && Schema::hasColumn('devices', 'last_ping');
            } catch (\Throwable) {
                self::$hasLastPingColumn = false;
            }
        }

        $cols = ['device_id', 'hostname', 'ip', 'status', 'disabled', 'os', 'version', 'last_polled'];
        if (self::$hasLastPingColumn) {
            $cols[] = 'last_ping';
        }

        return Device::query()
            ->whereIn('device_id', $deviceIds)
            ->get($cols);
    }

    /**
     * Extract target hostnames safely from a run record (before_snapshot or limit).
     *
     * @param array<string,mixed> $runRec
     * @return list<string>
     */
    private function extractRunTargetHostnames(array $runRec): array
    {
        $hosts = [];
        $before = is_array($runRec['before_snapshot'] ?? null) ? $runRec['before_snapshot'] : [];
        foreach ($before as $snap) {
            if (is_array($snap) && ! empty($snap['hostname'])) {
                $hosts[] = (string) $snap['hostname'];
            }
        }
        if ($hosts === [] && ! empty($runRec['limit_hostnames']) && is_string($runRec['limit_hostnames'])) {
            foreach (explode(',', $runRec['limit_hostnames']) as $h) {
                $h = trim($h);
                if ($h !== '') {
                    $hosts[] = $h;
                }
            }
        }

        return array_values(array_unique($hosts));
    }

    /**
     * Trigger post-change Oxidized backup when configured and not in read-only mode.
     *
     * @param array<string,mixed> $runRec
     */
    private function maybeTriggerPostChangeOxidizedBackup(array $runRec): void
    {
        if (function_exists('config')) {
            if ((bool) config('semaphore.read_only_mode', false) || ! (bool) config('semaphore.oxidized_auto_backup', false)) {
                return;
            }
        }
        if (! $this->oxidized->isEnabled()) {
            return;
        }
        $deviceIds = is_array($runRec['device_ids'] ?? null) ? $runRec['device_ids'] : [];
        if ($deviceIds === [] || count($deviceIds) > 25) {
            return;
        }

        try {
            $taskId = (int) ($runRec['task_id'] ?? 0);
            $actor = (string) ($runRec['username'] ?? 'librenms-semaphore');
            foreach ($this->loadDevices($deviceIds) as $dev) {
                $hn = trim((string) ($dev->hostname ?? ''));
                if ($hn !== '') {
                    $this->oxidized->triggerBackup($hn, "Post-change backup after Semaphore task #{$taskId}", $actor);
                }
            }
        } catch (\Throwable) {
            // Best-effort only: never fail or block run finalization.
        }
    }

    /**
     * Sync post-change Oxidized revisions and changed-line counts onto `semaphore_runs.oxidized_revisions`.
     *
     * @param array<string,mixed> $runRec
     * @param iterable<object> $devices
     * @return array<string,mixed>
     */
    private function syncOxidizedPostChange(array $runRec, iterable $devices, string $actor, bool $allowBackupTrigger): array
    {
        $revs = is_array($runRec['oxidized_revisions'] ?? null) ? $runRec['oxidized_revisions'] : [];
        if (! $this->oxidized->isEnabled()) {
            return $revs;
        }

        $devList = [];
        foreach ($devices as $dev) {
            $devList[] = $dev;
        }
        if ($devList === [] || count($devList) > 25) {
            return $revs;
        }

        $recordId = (int) ($runRec['id'] ?? 0);
        $taskId = (int) ($runRec['task_id'] ?? 0);
        $readOnly = function_exists('config') && (bool) config('semaphore.read_only_mode', false);
        $autoBak = $allowBackupTrigger && ! $readOnly && function_exists('config') && (bool) config('semaphore.oxidized_auto_backup', false);
        $changed = false;

        try {
            foreach ($devList as $dev) {
                $hn = trim((string) ($dev->hostname ?? ''));
                if ($hn === '') {
                    continue;
                }
                if ($autoBak) {
                    $this->oxidized->triggerBackup($hn, "Post-change backup after Semaphore task #{$taskId}", $actor);
                }
                $beforeOid = trim((string) ($revs[$hn]['before'] ?? ''));
                $latest = $this->oxidized->latestRevision($hn);
                if ($latest === null || empty($latest['oid'])) {
                    continue;
                }
                $afterOid = trim((string) $latest['oid']);
                $diffLines = 0;
                if ($beforeOid !== '' && $afterOid !== '' && $beforeOid !== $afterOid) {
                    $rawDiff = $this->oxidized->getDiff($hn, $beforeOid, $afterOid);
                    $diffLines = OxidizedService::countChangedDiffLines($rawDiff);
                }
                $revs[$hn] = [
                    'before' => $beforeOid !== '' ? $beforeOid : null,
                    'after' => $afterOid,
                    'changed_lines' => $diffLines,
                ];
                $changed = true;
            }

            if ($changed && $recordId > 0) {
                $this->runs->saveOxidizedRevisions($recordId, $revs);
            }
        } catch (\Throwable) {
            // Best-effort only: never fail validation if Oxidized is unreachable.
        }

        return $revs;
    }
}
