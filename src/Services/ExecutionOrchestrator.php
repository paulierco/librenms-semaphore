<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest;
use LibreNMS\Plugins\Semaphore\Exceptions\DeviceLockUnavailableException;
use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreHttpException;
use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreTransportException;
use RuntimeException;

/**
 * Unified execution orchestrator (Section 9 architecture):
 *   1. Execution idempotency check
 *   2. Per-device atomic locking (DeviceLockService)
 *   3. Pre-execution LibreNMS health snapshot + optional Pre-flight enforcement
 *   4. Fail-closed LibreNMS maintenance window scheduling
 *   5. Canonical `semaphore_runs` persistence (run_uuid, git_ref, ticket, approval)
 *   6. Semaphore trigger + compensating maintenance rollback on definitive rejection
 *      vs safe preservation on ambiguous network timeout.
 */
final class ExecutionOrchestrator
{
    public function __construct(
        private readonly TaskService $tasks,
        private readonly MaintenanceService $maintenance,
        private readonly RunRecordStore $runs,
        private readonly DeviceLockService $locks,
        private readonly DeviceStateSnapshotService $snapshots,
    ) {}

    /**
     * @return array{
     *   task:?array<string,mixed>,
     *   maintId:?int,
     *   runUuid:?string,
     *   idempotentReplay:bool,
     *   errorResponse:?JsonResponse
     * }
     */
    public function execute(ExecutionRequest $req): array
    {
        // 1. Execution idempotency: prevent duplicate triggers on retries/double-clicks.
        if ($req->idempotencyKey !== null && trim($req->idempotencyKey) !== '') {
            $existing = $this->runs->findByIdempotencyKey($req->projectId, $req->userId, $req->idempotencyKey);
            if ($existing !== null && ! empty($existing['task_id'])) {
                try {
                    $task = $this->tasks->taskMetadata((int) $existing['task_id'], $req->projectId);

                    return [
                        'task' => $task,
                        'maintId' => $existing['maintenance_schedule_id'],
                        'runUuid' => $existing['run_uuid'],
                        'idempotentReplay' => true,
                        'errorResponse' => null,
                    ];
                } catch (\Throwable) {
                }
            }
        }

        // 2. Acquire renewable execution reservation locks across all target devices (fail closed -> HTTP 503 if unavailable).
        $runUuid = RunRecordStore::generateUuid();
        $lockTtl = max(60, min(7200, (int) config('semaphore.lock_ttl_seconds', 1800)));
        try {
            $lock = $this->locks->acquire($req->allDeviceIds, $runUuid, $lockTtl);
        } catch (DeviceLockUnavailableException $e) {
            return [
                'task' => null,
                'maintId' => null,
                'runUuid' => null,
                'idempotentReplay' => false,
                'errorResponse' => ErrorSanitizer::json(
                    $e,
                    'Device concurrency locking service is unavailable — execution aborted to prevent conflicting runs.',
                    503,
                    ['action' => 'device_lock', 'template_id' => $req->template['id'] ?? 0]
                ),
            ];
        }
        if (! $lock['acquired']) {
            return [
                'task' => null,
                'maintId' => null,
                'runUuid' => null,
                'idempotentReplay' => false,
                'errorResponse' => response()->json([
                    'ok' => false,
                    'error' => 'Another automation job is currently running on device ID(s): '.implode(', ', $lock['busyDeviceIds']).'. Wait for it to finish before starting a new job.',
                ], 409),
            ];
        }

        $keepLock = false;
        try {
            // 3. Pre-execution LibreNMS health snapshot & optional Pre-flight enforcement.
            $beforeSnapshot = [];
            try {
                if (class_exists(Device::class) && $req->allDeviceIds !== []) {
                    $snapDevices = Device::query()
                        ->whereIn('device_id', $req->allDeviceIds)
                        ->get(['device_id', 'hostname', 'ip', 'status', 'disabled', 'os', 'version']);
                    $beforeSnapshot = $this->snapshots->captureForDevices($snapDevices);

                    if ((bool) config('semaphore.preflight_enforce', false)
                        && ! ($req->dryRun && SemaphorePolicy::isDryRunBypassAllowed((int) $req->template['id']))) {
                        $pfTargets = [];
                        foreach ($snapDevices as $sd) {
                            $tHost = SemaphorePolicy::deviceTarget($sd);
                            if ($tHost === null) {
                                continue;
                            }
                            $pfTargets[] = [
                                'device_id' => (int) $sd->device_id,
                                'hostname' => (string) $sd->hostname,
                                'target' => $tHost,
                                'ip' => SemaphorePolicy::deviceIp($sd),
                                'maintenance_state' => $this->maintenance->deviceMaintenanceState($sd),
                            ];
                        }
                        $recent = $this->tasks->recentTasks([$req->template], 40, $req->projectId);
                        $required = PreflightService::requiredChecksForTemplate((int) $req->template['id'], ! empty($req->template['requiresConfirm']));
                        $pf = PreflightService::evaluate($pfTargets, $beforeSnapshot, $recent, $required, $req->maintenanceMinutes, 10.0, (bool) config('semaphore.preflight_ssh', false));
                        if (! $pf['ready']) {
                            return [
                                'task' => null,
                                'maintId' => null,
                                'runUuid' => null,
                                'idempotentReplay' => false,
                                'errorResponse' => response()->json([
                                    'ok' => false,
                                    'error' => 'Deployment blocked by Pre-flight checks ('.$pf['blockerCount'].' blocker'.($pf['blockerCount'] === 1 ? '' : 's').') — resolve failed checks first.',
                                    'preflight' => $pf,
                                ], 422),
                            ];
                        }
                    }
                }
            } catch (\Throwable) {
            }

            // 4. Fail-closed maintenance scheduling.
            $maintId = null;
            if ($req->maintenanceMinutes > 0 && $req->uncoveredIds !== []) {
                try {
                    $maintId = $this->maintenance->scheduleForDevices($req->uncoveredIds, $req->maintenanceMinutes, (string) $req->template['name'], $req->username);
                } catch (RuntimeException $e) {
                    AuditLogger::recordMaintenanceFailure($req->username, (string) $req->template['name'], $e->getMessage(), $req->auditDevice);

                    return [
                        'task' => null,
                        'maintId' => null,
                        'runUuid' => null,
                        'idempotentReplay' => false,
                        'errorResponse' => ErrorSanitizer::json(
                            $e,
                            'Failed to create LibreNMS maintenance window — Semaphore execution aborted.',
                            503,
                            ['action' => 'scheduleForDevices', 'template_id' => $req->template['id']]
                        ),
                    ];
                }
            }

            // 5. Persist canonical run record before calling Semaphore.
            $recordId = $this->runs->createPending(
                $req->projectId,
                (int) $req->template['id'],
                $req->userId,
                $req->username,
                $req->allDeviceIds,
                $maintId,
                [
                    'run_uuid' => $runUuid,
                    'instance_id' => $req->instanceId,
                    'git_ref' => $req->gitBranch,
                    'change_ticket' => $req->changeTicket,
                    'approval_id' => $req->approvalId,
                    'approval_state' => $req->approvalState,
                    'idempotency_key' => $req->idempotencyKey,
                ]
            );
            if ($beforeSnapshot !== []) {
                $this->runs->saveBeforeSnapshot($recordId, $beforeSnapshot);
            }

            // 6. Trigger Semaphore task with compensating cleanup on definitive rejection.
            try {
                $task = $this->tasks->trigger(
                    (int) $req->template['id'],
                    $req->targets,
                    $req->username,
                    $req->dryRun,
                    $req->debug,
                    $req->note,
                    $req->scopeLabel,
                    $req->projectId,
                    $req->diff,
                    $req->tags,
                    $req->skipTags,
                    $req->gitBranch,
                    $req->survey
                );
                $this->runs->markSubmitted($recordId, (int) ($task['id'] ?? 0));
                // Retain the execution reservation lock until Semaphore reports a terminal task state.
                $keepLock = true;

                return [
                    'task' => $task,
                    'maintId' => $maintId,
                    'runUuid' => $runUuid,
                    'idempotentReplay' => false,
                    'errorResponse' => null,
                ];
            } catch (SemaphoreTransportException $e) {
                $this->runs->markAmbiguousTimeout($recordId);
                // Keep lock reserved on ambiguous timeout because Semaphore may have accepted the job.
                $keepLock = true;

                return [
                    'task' => null,
                    'maintId' => $maintId,
                    'runUuid' => $runUuid,
                    'idempotentReplay' => false,
                    'errorResponse' => ErrorSanitizer::json(
                        $e,
                        'Semaphore request timed out — submission outcome is ambiguous.'
                            .($maintId !== null ? " Maintenance window #{$maintId} was kept active because Semaphore may have accepted the job." : ''),
                        504,
                        ['action' => 'trigger', 'template_id' => $req->template['id'], 'maintenance_schedule_id' => $maintId],
                        ['ambiguous' => true, 'maintenance_schedule_id' => $maintId, 'run_uuid' => $runUuid]
                    ),
                ];
            } catch (InvalidArgumentException|SemaphoreHttpException $e) {
                $cleaned = $this->maintenance->cancelCreatedSchedule($maintId);
                $this->runs->markFailedTrigger($recordId, $cleaned);
                if ($cleaned && $maintId !== null) {
                    AuditLogger::recordMaintenanceCleanup($req->username, $maintId, 'Semaphore rejected task submission');
                }
                if ($e instanceof InvalidArgumentException) {
                    return [
                        'task' => null,
                        'maintId' => null,
                        'runUuid' => null,
                        'idempotentReplay' => false,
                        'errorResponse' => response()->json(['ok' => false, 'error' => $e->getMessage()], 422),
                    ];
                }

                return [
                    'task' => null,
                    'maintId' => null,
                    'runUuid' => null,
                    'idempotentReplay' => false,
                    'errorResponse' => ErrorSanitizer::json(
                        $e,
                        'Semaphore rejected the task submission.',
                        502,
                        ['action' => 'trigger', 'template_id' => $req->template['id'], 'status_code' => $e->statusCode]
                    ),
                ];
            }
        } finally {
            // Release immediately ONLY when execution did not start (preflight/maintenance/definitive rejection).
            if (! $keepLock) {
                $this->locks->release($req->allDeviceIds, $runUuid);
            }
        }
    }
}
