<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest;
use LibreNMS\Plugins\Semaphore\DTO\PolicyContext;
use LibreNMS\Plugins\Semaphore\DTO\PolicyDecision;
use LibreNMS\Plugins\Semaphore\Exceptions\DeviceLockUnavailableException;
use LibreNMS\Plugins\Semaphore\Exceptions\LimitMismatchException;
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
        private readonly ?ChangeApprovalService $approvals = null,
        private readonly ?AutomationRbacService $rbac = null,
        private readonly ?TemplatePolicyStore $policyStore = null,
        private readonly ?PolicyGuard $policyGuard = null,
    ) {}

    /** Compute a deterministic parameter fingerprint for idempotency binding (2.4). */
    public static function computeParamsHash(ExecutionRequest $req): string
    {
        $ids = $req->allDeviceIds;
        sort($ids);
        $canonical = [
            'project_id' => $req->projectId,
            'template_id' => (int) ($req->template['id'] ?? 0),
            'device_ids' => $ids,
            'dry_run' => $req->dryRun,
            'git_branch' => (string) ($req->gitBranch ?? ''),
            'tags' => (string) ($req->tags ?? ''),
            'skip_tags' => (string) ($req->skipTags ?? ''),
        ];

        return hash('sha256', (string) json_encode($canonical));
    }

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
        // Global emergency read-only mode blocks ALL task triggers, rollout waves, port actions, and retries (#8).
        if ((bool) config('semaphore.read_only_mode', false)) {
            return [
                'task' => null,
                'maintId' => null,
                'runUuid' => null,
                'idempotentReplay' => false,
                'errorResponse' => response()->json([
                    'ok' => false,
                    'error' => 'Semaphore plugin is currently in emergency Read-Only Mode. Execution is disabled.',
                ], 423),
            ];
        }

        $paramsHash = self::computeParamsHash($req);

        // 0. Server-side Policy, Granular RBAC (#4), ServiceNow Ticket (#4) & Change Approval (#3) gates.
        $tplId = (int) ($req->template['id'] ?? 0);
        $tplPolicy = is_array($req->template['policy'] ?? null)
            ? $req->template['policy']
            : TemplatePolicyService::resolveEffectivePolicy(
                $tplId,
                (string) ($req->template['name'] ?? ''),
                $this->policyStore?->findForTemplate($req->projectId, $tplId)
            );
        $riskLevel = strtolower((string) ($tplPolicy['risk_level'] ?? 'medium'));
        $dryRunBypass = $req->dryRun && ! empty($tplPolicy['safe_dry_run']) && SemaphorePolicy::isDryRunBypassAllowed($tplId);

        $requiresApproval = ! $dryRunBypass && ! empty($tplPolicy['require_approval']);
        $effectiveApprovalState = 'not_required';
        $verifiedApprovalId = null;

        // 0a. Granular Automation RBAC (when SEMAPHORE_RBAC_ENABLED=true)
        if ((bool) config('semaphore.rbac_enabled', false)) {
            $rbacService = $this->rbac ?? (class_exists(AutomationRbacService::class) ? new AutomationRbacService() : null);
            $roleRec = $rbacService?->findForUser($req->userId);
            if ($roleRec === null) {
                return [
                    'task' => null,
                    'maintId' => null,
                    'runUuid' => null,
                    'idempotentReplay' => false,
                    'errorResponse' => response()->json([
                        'ok' => false,
                        'error' => 'Granular RBAC is enabled and your user has no assigned automation role.',
                    ], 403),
                ];
            }
            $action = AutomationRbacService::actionForRiskLevel($riskLevel);
            $eval = AutomationRbacService::evaluate($roleRec['role'], $action, $roleRec['scope'], [
                'project_id' => $req->projectId,
                'risk_level' => $riskLevel,
            ]);
            if ($eval['decision'] === 'deny') {
                return [
                    'task' => null,
                    'maintId' => null,
                    'runUuid' => null,
                    'idempotentReplay' => false,
                    'errorResponse' => response()->json(['ok' => false, 'error' => $eval['reason']], 403),
                ];
            }
            if ($eval['decision'] === 'approval' && ! $dryRunBypass) {
                $requiresApproval = true;
            }
        }

        // 0b. ServiceNow Change Ticket enforcement (when SEMAPHORE_SERVICENOW_REQUIRE_TICKET=true)
        if ((bool) config('semaphore.servicenow_require_ticket', false)
            && ! $dryRunBypass
            && in_array($riskLevel, ['high', 'critical'], true)
        ) {
            try {
                ChangeApprovalService::validateTicketFormat($req->changeTicket);
            } catch (InvalidArgumentException $e) {
                return [
                    'task' => null,
                    'maintId' => null,
                    'runUuid' => null,
                    'idempotentReplay' => false,
                    'errorResponse' => response()->json(['ok' => false, 'error' => $e->getMessage()], 422),
                ];
            }
            $snUrl = trim((string) config('semaphore.servicenow_url', ''));
            $snToken = trim((string) config('semaphore.servicenow_token', ''));
            if ($snUrl !== '' && $snToken !== '') {
                $snCheck = ChangeApprovalService::verifyServiceNowTicket((string) $req->changeTicket, $req->targets);
                if (! $snCheck['verified']) {
                    return [
                        'task' => null,
                        'maintId' => null,
                        'runUuid' => null,
                        'idempotentReplay' => false,
                        'errorResponse' => response()->json(['ok' => false, 'error' => 'ServiceNow live verification failed: '.$snCheck['reason']], 403),
                    ];
                }
            }
        }

        // 0c. Server-side Change Approval verification (never trust client-supplied approval_id or approval_state)
        $approvalSvc = $this->approvals;
        if ($approvalSvc === null && ($requiresApproval || $req->approvalId !== null) && class_exists(ChangeApprovalService::class)) {
            $approvalSvc = new ChangeApprovalService();
        }
        if ($req->approvalId !== null) {
            $approvalRec = $approvalSvc?->find($req->approvalId);
            if ($req->rolloutId !== null && $req->rolloutId > 0) {
                $val = ChangeApprovalService::validateClaimedRolloutApproval(
                    $approvalRec,
                    $req->rolloutId,
                    $req->projectId,
                    $tplId,
                    $req->allDeviceIds,
                    (string) ($req->rolloutPlanHash ?? ''),
                    $req->userId,
                );
            } else {
                $canonicalHash = ChangeApprovalService::computeCanonicalParamsHash([
                    'project_id' => $req->projectId,
                    'template_id' => $tplId,
                    'device_ids' => $req->allDeviceIds,
                    'dry_run' => $req->dryRun,
                    'diff' => $req->diff,
                    'tags' => (string) ($req->tags ?? ''),
                    'skip_tags' => (string) ($req->skipTags ?? ''),
                    'git_branch' => (string) ($req->gitBranch ?? ''),
                    'survey' => $req->survey,
                ]);
                $val = ChangeApprovalService::validateApprovedRecord(
                    $approvalRec,
                    $req->projectId,
                    $tplId,
                    $req->allDeviceIds,
                    $req->userId,
                    $canonicalHash,
                );
            }
            if (! $val['valid']) {
                return [
                    'task' => null,
                    'maintId' => null,
                    'runUuid' => null,
                    'idempotentReplay' => false,
                    'errorResponse' => response()->json(['ok' => false, 'error' => $val['reason']], 403),
                ];
            }
            $verifiedApprovalId = $req->approvalId;
            $effectiveApprovalState = 'approved';
        } elseif ($requiresApproval) {
            return [
                'task' => null,
                'maintId' => null,
                'runUuid' => null,
                'idempotentReplay' => false,
                'errorResponse' => response()->json([
                    'ok' => false,
                    'error' => 'Change approval is required for this template/role before execution.',
                ], 403),
            ];
        }

        // 0d. Centralized template policy guard (Finding A1): OS/model compatibility,
        // max_parallel_hosts, maintenance requirement, and typed confirmation — BEFORE
        // taking any device locks, so every execution path enforces identical rules.
        $guard = $this->policyGuard ?? new PolicyGuard();
        $guardDevices = $req->targetDevices;
        if ($guardDevices === null) {
            $guardDevices = [];
            $requestedDeviceIds = array_values(array_unique(array_filter(
                array_map('intval', $req->allDeviceIds),
                static fn (int $id): bool => $id > 0
            )));
            if ($requestedDeviceIds !== []) {
                $metadataUnavailable = null;
                if (! class_exists(Device::class)) {
                    $metadataUnavailable = 'Device model unavailable while evaluating template policy guard.';
                } else {
                    try {
                        $loaded = Device::query()
                            ->whereIn('device_id', $requestedDeviceIds)
                            ->get(['device_id', 'hostname', 'ip', 'os', 'hardware']);
                        foreach ($loaded as $gd) {
                            $guardDevices[] = [
                                'device_id' => (int) $gd->device_id,
                                'hostname' => (string) $gd->hostname,
                                'os' => (string) ($gd->os ?? ''),
                                'hardware' => (string) ($gd->hardware ?? ''),
                                'target' => SemaphorePolicy::deviceTarget($gd) ?? (string) $gd->hostname,
                                'maintenance_state' => $this->maintenance->deviceMaintenanceState($gd),
                            ];
                        }
                        if (count($guardDevices) < count($requestedDeviceIds)) {
                            $metadataUnavailable = 'Unable to load complete target device metadata ('.count($guardDevices).'/'.count($requestedDeviceIds).' loaded); refusing execution.';
                        }
                    } catch (\Throwable) {
                        $metadataUnavailable = 'Failed to load target device metadata while evaluating template policy guard; refusing execution.';
                    }
                }
                if ($metadataUnavailable !== null) {
                    $unavailableDecision = PolicyDecision::deny('device_metadata_unavailable', $metadataUnavailable, 503);

                    return [
                        'task' => null,
                        'maintId' => null,
                        'runUuid' => null,
                        'idempotentReplay' => false,
                        'errorResponse' => $unavailableDecision->toJsonResponse(),
                    ];
                }
            }
        }
        $policyDecision = $guard->evaluate(new PolicyContext(
            templateId: $tplId,
            templateName: (string) ($req->template['name'] ?? "Template #{$tplId}"),
            policy: $tplPolicy,
            devices: $guardDevices,
            operation: $req->operation,
            dryRun: $req->dryRun,
            maintenanceMinutes: $req->maintenanceMinutes,
            confirmText: $req->confirmText,
            confirmExpected: $req->confirmExpected,
            survey: $req->survey,
            confirmedBy: $req->confirmedBy,
            confirmedAt: $req->confirmedAt,
            skipMaintenanceIfNoState: true,
        ));
        if (! $policyDecision->allowed) {
            return [
                'task' => null,
                'maintId' => null,
                'runUuid' => null,
                'idempotentReplay' => false,
                'errorResponse' => $policyDecision->toJsonResponse(),
            ];
        }

        // 1. Execution idempotency (2.4): covers pending, submitted, running, success, AND ambiguous_timeout.
        if ($req->idempotencyKey !== null && trim($req->idempotencyKey) !== '') {
            $existing = $this->runs->findByIdempotencyKey($req->projectId, $req->userId, $req->idempotencyKey);
            if ($existing !== null) {
                if (! empty($existing['params_hash']) && $existing['params_hash'] !== $paramsHash) {
                    return [
                        'task' => null,
                        'maintId' => null,
                        'runUuid' => $existing['run_uuid'],
                        'idempotentReplay' => false,
                        'errorResponse' => response()->json([
                            'ok' => false,
                            'error' => 'Idempotency key was already used with different execution parameters.',
                            'run_uuid' => $existing['run_uuid'],
                        ], 422),
                    ];
                }
                if (in_array((string) ($existing['status'] ?? ''), ['ambiguous_timeout', 'pending'], true) || empty($existing['task_id'])) {
                    return [
                        'task' => null,
                        'maintId' => $existing['maintenance_schedule_id'],
                        'runUuid' => $existing['run_uuid'],
                        'idempotentReplay' => true,
                        'errorResponse' => response()->json([
                            'ok' => false,
                            'error' => "Previous submission with this idempotency key is in '{$existing['status']}' state (run {$existing['run_uuid']}). Reconcile the task in Semaphore before resubmitting to prevent duplicate execution.",
                            'ambiguous' => ($existing['status'] ?? '') === 'ambiguous_timeout',
                            'run_uuid' => $existing['run_uuid'],
                            'maintenance_schedule_id' => $existing['maintenance_schedule_id'],
                        ], 409),
                    ];
                }
                try {
                    $task = $this->tasks->taskMetadata((int) $existing['task_id'], $req->projectId);

                    return [
                        'task' => $task,
                        'maintId' => $existing['maintenance_schedule_id'],
                        'runUuid' => $existing['run_uuid'],
                        'idempotentReplay' => true,
                        'errorResponse' => null,
                    ];
                } catch (\Throwable $e) {
                    return [
                        'task' => null,
                        'maintId' => $existing['maintenance_schedule_id'],
                        'runUuid' => $existing['run_uuid'],
                        'idempotentReplay' => true,
                        'errorResponse' => ErrorSanitizer::json(
                            $e,
                            "Previous submission already created task #{$existing['task_id']} (run {$existing['run_uuid']}), but Semaphore could not be queried to replay its status.",
                            503,
                            ['action' => 'idempotent_replay', 'task_id' => $existing['task_id']],
                            ['run_uuid' => $existing['run_uuid'], 'task_id' => $existing['task_id']]
                        ),
                    ];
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
            // 3. Pre-execution LibreNMS health snapshot & fail-closed Pre-flight enforcement (2.3).
            $enforcePreflight = (bool) config('semaphore.preflight_enforce', false)
                && ! ($req->dryRun && SemaphorePolicy::isDryRunBypassAllowed((int) $req->template['id']));
            $beforeSnapshot = [];
            if (class_exists(Device::class) && $req->allDeviceIds !== []) {
                try {
                    $snapDevices = Device::query()
                        ->whereIn('device_id', $req->allDeviceIds)
                        ->get(['device_id', 'hostname', 'ip', 'status', 'disabled', 'os', 'version', 'last_polled']);
                    $beforeSnapshot = $this->snapshots->captureForDevices($snapDevices);

                    // 4.6 Oxidized backup freshness & baseline revision capture (when Oxidized is configured)
                    $oxidizedRevisions = [];
                    $oxidized = new OxidizedService();
                    if ($oxidized->isEnabled() && count($snapDevices) <= 25) {
                        $maxAge = max(1, (int) config('semaphore.oxidized_max_age_hours', 24));
                        $autoBak = (bool) config('semaphore.oxidized_auto_backup', false) && ! $req->dryRun;
                        foreach ($snapDevices as $sd) {
                            $did = (int) $sd->device_id;
                            $hn = (string) $sd->hostname;
                            $fresh = $oxidized->checkBackupFreshness($hn, $maxAge);
                            if (isset($beforeSnapshot[$did])) {
                                $beforeSnapshot[$did]['oxidized_fresh'] = $fresh['fresh'];
                                $beforeSnapshot[$did]['oxidized_status'] = $fresh['status'];
                                $beforeSnapshot[$did]['oxidized_revision'] = $fresh['revision'];
                            }
                            if ($fresh['revision'] !== null) {
                                $oxidizedRevisions[$hn] = ['before' => $fresh['revision'], 'after' => null];
                            }
                            if ($autoBak) {
                                $oxidized->triggerBackup($hn, "Pre-change backup before {$req->template['name']}", $req->username);
                            }
                        }
                    }

                    if ($enforcePreflight) {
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
                        if (count($pfTargets) < count($req->allDeviceIds)) {
                            return [
                                'task' => null,
                                'maintId' => null,
                                'runUuid' => null,
                                'idempotentReplay' => false,
                                'errorResponse' => response()->json([
                                    'ok' => false,
                                    'error' => 'Pre-flight check incomplete — not all target devices could be evaluated; execution blocked.',
                                ], 503),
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
                } catch (\Throwable $e) {
                    if ($enforcePreflight) {
                        return [
                            'task' => null,
                            'maintId' => null,
                            'runUuid' => null,
                            'idempotentReplay' => false,
                            'errorResponse' => ErrorSanitizer::json(
                                $e,
                                'Pre-flight enforcement is enabled, but pre-flight evaluation failed — execution aborted for safety.',
                                503,
                                ['action' => 'preflight_enforce', 'template_id' => $req->template['id'] ?? 0]
                            ),
                        ];
                    }
                }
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

            // 5. Persist canonical run record before calling Semaphore (fail closed — 2.12).
            // Strip any secret-typed survey values so credentials are never persisted; mark
            // `__has_secret` so `retryFailed` refuses to replay with missing secret values.
            $storedSurvey = self::sanitizeSurveyForStorage($req->template['surveyVars'] ?? [], $req->survey);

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
                    'dry_run' => $req->dryRun,
                    'rollout_id' => $req->rolloutId,
                    'git_ref' => $req->gitBranch,
                    'survey' => $storedSurvey,
                    'tags' => $req->tags,
                    'skip_tags' => $req->skipTags,
                    'diff' => $req->diff,
                    'change_ticket' => $req->changeTicket,
                    'approval_id' => $verifiedApprovalId,
                    'approval_state' => $effectiveApprovalState,
                    'idempotency_key' => $req->idempotencyKey,
                    'params_hash' => $paramsHash,
                ]
            );
            if ($recordId === null) {
                $cleaned = $this->maintenance->cancelCreatedSchedule($maintId);
                if ($cleaned && $maintId !== null) {
                    AuditLogger::recordMaintenanceCleanup($req->username, $maintId, 'Run record persistence failed before Semaphore trigger');
                }

                return [
                    'task' => null,
                    'maintId' => null,
                    'runUuid' => null,
                    'idempotentReplay' => false,
                    'errorResponse' => response()->json([
                        'ok' => false,
                        'error' => 'Failed to persist automation run record — execution aborted for safety.',
                    ], 503),
                ];
            }
            if ($beforeSnapshot !== []) {
                $this->runs->saveBeforeSnapshot($recordId, $beforeSnapshot);
            }
            if (! empty($oxidizedRevisions)) {
                $this->runs->saveOxidizedRevisions($recordId, $oxidizedRevisions);
            }

            // 5b. Atomically claim verified single-use approval before calling Semaphore to prevent replay (#3).
            // Rollout approvals are already claimed (`status='in_use'`) once when the rollout is created.
            $approvalClaimed = false;
            if ($req->rolloutId === null && $verifiedApprovalId !== null && $approvalSvc !== null) {
                $approvalClaimed = $approvalSvc->claimApproved($verifiedApprovalId, $req->projectId, $tplId, $req->allDeviceIds, $req->userId, $canonicalHash ?? null);
                if (! $approvalClaimed) {
                    $cleaned = $this->maintenance->cancelCreatedSchedule($maintId);
                    $this->runs->markFailedTrigger($recordId, $cleaned);

                    return [
                        'task' => null,
                        'maintId' => null,
                        'runUuid' => null,
                        'idempotentReplay' => false,
                        'errorResponse' => response()->json([
                            'ok' => false,
                            'error' => "Approval #{$verifiedApprovalId} was already consumed or is no longer valid.",
                        ], 409),
                    ];
                }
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
                $taskId = (int) ($task['id'] ?? 0);
                if ($taskId <= 0) {
                    // Missing or 0 task ID after 2xx POST is ambiguous — retain lock and maintenance (#16).
                    $this->runs->markAmbiguousTimeout($recordId);
                    $keepLock = true;

                    return [
                        'task' => null,
                        'maintId' => $maintId,
                        'runUuid' => $runUuid,
                        'idempotentReplay' => false,
                        'errorResponse' => response()->json([
                            'ok' => false,
                            'error' => 'Semaphore returned a response without a valid task ID — outcome is ambiguous. Reconcile in Semaphore before resubmitting.',
                            'ambiguous' => true,
                            'maintenance_schedule_id' => $maintId,
                            'run_uuid' => $runUuid,
                        ], 504),
                    ];
                }
                $this->runs->markSubmitted($recordId, $taskId);
                if ($approvalClaimed && $verifiedApprovalId !== null && $approvalSvc !== null) {
                    $approvalSvc->markExecuted($verifiedApprovalId, $taskId);
                }
                // Retain the execution reservation lock until Semaphore reports a terminal task state.
                $keepLock = true;

                return [
                    'task' => $task,
                    'maintId' => $maintId,
                    'runUuid' => $runUuid,
                    'idempotentReplay' => false,
                    'errorResponse' => null,
                ];
            } catch (LimitMismatchException $e) {
                // Keep device lock and maintenance window active — task may still be running!
                $keepLock = true;
                if ($e->taskId > 0) {
                    $this->runs->markSubmitted($recordId, $e->taskId);
                }
                // Call markAmbiguousTimeout AFTER markSubmitted so ambiguous/limit_violation status is preserved.
                $this->runs->markAmbiguousTimeout($recordId);
                AuditLogger::recordResourceChange($req->username, 'CRITICAL limit_violation: '.$e->getMessage(), 'task', $e->taskId);

                return [
                    'task' => null,
                    'maintId' => $maintId,
                    'runUuid' => $runUuid,
                    'idempotentReplay' => false,
                    'errorResponse' => response()->json([
                        'ok' => false,
                        'error' => $e->getMessage(),
                        'limit_violation' => true,
                        'stop_succeeded' => $e->stopSucceeded,
                        'task_id' => $e->taskId > 0 ? $e->taskId : null,
                        'run_uuid' => $runUuid,
                    ], 504),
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
                // Reverse-proxy 502/503/504 on POST may have already started the task — treat as ambiguous (#16).
                if ($e instanceof SemaphoreHttpException && in_array($e->statusCode, [502, 503, 504], true)) {
                    $this->runs->markAmbiguousTimeout($recordId);
                    $keepLock = true;

                    return [
                        'task' => null,
                        'maintId' => $maintId,
                        'runUuid' => $runUuid,
                        'idempotentReplay' => false,
                        'errorResponse' => ErrorSanitizer::json(
                            $e,
                            "Semaphore returned HTTP {$e->statusCode} during task submission — outcome is ambiguous. Reconcile in Semaphore before resubmitting.",
                            504,
                            ['action' => 'trigger', 'template_id' => $req->template['id'], 'status_code' => $e->statusCode],
                            ['ambiguous' => true, 'maintenance_schedule_id' => $maintId, 'run_uuid' => $runUuid]
                        ),
                    ];
                }
                if ($approvalClaimed && $verifiedApprovalId !== null && $approvalSvc !== null) {
                    $approvalSvc->releaseClaim($verifiedApprovalId);
                }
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

    /**
     * Prepare survey values for persistence in `semaphore_runs.survey_json`.
     * Secret-typed survey fields are never written to the database; if any secret
     * field was provided, a `['__has_secret' => true]` marker is stored so
     * `retryFailed` explicitly refuses replay instead of running with blanks.
     *
     * @param list<array<string,mixed>> $surveyVars
     * @param array<string,mixed> $surveyInput
     * @return array<string,mixed>
     */
    public static function sanitizeSurveyForStorage(array $surveyVars, array $surveyInput): array
    {
        $secretKeys = [];
        foreach ($surveyVars as $sv) {
            if (! is_array($sv)) {
                continue;
            }
            $name = (string) ($sv['name'] ?? '');
            $type = strtolower((string) ($sv['type'] ?? 'string'));
            if ($name !== '' && $type === 'secret') {
                $secretKeys[$name] = true;
            }
        }

        $clean = [];
        foreach ($surveyInput as $k => $v) {
            $key = (string) $k;
            if (isset($secretKeys[$key])) {
                if ($v !== null && (string) $v !== '') {
                    return ['__has_secret' => true];
                }
                continue;
            }
            if (is_scalar($v)) {
                $clean[$key] = $v;
            }
        }

        return $clean;
    }
}
