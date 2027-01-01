<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest;
use LibreNMS\Plugins\Semaphore\DTO\PolicyContext;
use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreHttpException;
use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreTransportException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
use LibreNMS\Plugins\Semaphore\Services\AutomationRbacService;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\DeviceLockService;
use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\ExecutionOrchestrator;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\OxidizedService;
use LibreNMS\Plugins\Semaphore\Services\PolicyGuard;
use LibreNMS\Plugins\Semaphore\Services\PostRunValidationService;
use LibreNMS\Plugins\Semaphore\Services\PreflightService;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\StructuredResultService;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;
use RuntimeException;

final class SemaphoreTaskController
{
    public function runDevice(Device $device, Request $request, TaskService $service, MaintenanceService $maintenance, RunRecordStore $runs): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        if ((bool) config('semaphore.read_only_mode', false)) {
            return response()->json(['ok' => false, 'error' => 'Semaphore plugin is currently in Read-Only Mode. Execution is disabled.'], 423);
        }
        Gate::authorize('update', $device);

        $projectId = $this->requestedProject($request);
        $templateId = (int) $request->input('template_id', 0);
        $dryRun = (bool) $request->boolean('dry_run', false);
        $diff = (bool) $request->boolean('diff', false);
        $debug = (bool) $request->boolean('debug', false);
        $note = is_string($request->input('note')) ? $request->input('note') : null;
        $tags = is_string($request->input('tags')) ? $request->input('tags') : null;
        $skipTags = is_string($request->input('skip_tags')) ? $request->input('skip_tags') : null;
        $gitBranch = is_string($request->input('git_branch')) ? $request->input('git_branch') : null;
        $survey = is_array($request->input('survey')) ? $request->input('survey') : [];
        $confirmText = is_string($request->input('confirm_text')) ? trim($request->input('confirm_text')) : '';
        $dryRunBypass = $dryRun && SemaphorePolicy::isDryRunBypassAllowed($templateId);
        $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));

        $target = SemaphorePolicy::deviceTarget($device);
        if ($target === null) {
            return response()->json(['ok' => false, 'error' => 'Device does not have a valid Ansible target hostname or IP.'], 422);
        }

        try {
            $resolvedProject = $service->resolveProjectId($projectId);
            $template = $this->findTemplate($service, $templateId, $resolvedProject);
            $policy = TemplatePolicyService::resolveEffectivePolicy(
                $templateId,
                (string) $template['name'],
                app(TemplatePolicyStore::class)->findForTemplate($resolvedProject, $templateId)
            );
            // Use the exact same dry-run bypass rule as PolicyGuard and ExecutionOrchestrator.
            $dryRunBypass = $dryRun && ! empty($policy['safe_dry_run']) && SemaphorePolicy::isDryRunBypassAllowed($templateId);
            $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));
            $maintState = $maintenance->deviceMaintenanceState($device);

            $decision = app(PolicyGuard::class)->evaluate(new PolicyContext(
                templateId: $templateId,
                templateName: (string) $template['name'],
                policy: $policy,
                devices: [[
                    'device_id' => (int) $device->device_id,
                    'hostname' => (string) $device->hostname,
                    'os' => (string) ($device->os ?? ''),
                    'hardware' => (string) ($device->hardware ?? ''),
                    'target' => $target,
                    'maintenance_state' => $maintState,
                ]],
                operation: PolicyContext::OP_RUN,
                dryRun: $dryRun,
                maintenanceMinutes: $maintMinutes,
                confirmText: $confirmText,
                confirmExpected: (string) $device->hostname,
                user: $request->user(),
                survey: $survey,
            ));
            if (! $decision->allowed) {
                return $decision->toJsonResponse();
            }
            $uncoveredIds = is_array($decision->details['maintenance']['uncoveredIds'] ?? null)
                ? $decision->details['maintenance']['uncoveredIds']
                : [];

            $user = $request->user();
            $username = (string) ($user?->username ?: 'user');
            $userId = (int) ($user?->user_id ?? 0);

            $exec = $this->executeWithMaintenance(
                $service,
                $maintenance,
                $runs,
                $resolvedProject,
                $template,
                [$target],
                [(int) $device->device_id],
                $uncoveredIds,
                $maintMinutes,
                $userId,
                $username,
                $dryRun,
                $debug,
                $note,
                "device {$device->hostname}",
                $diff,
                $tags,
                $skipTags,
                $gitBranch,
                $survey,
                $device,
                PolicyContext::OP_RUN,
                $confirmText,
                (string) $device->hostname,
            );
            if ($exec['errorResponse'] !== null) {
                return $exec['errorResponse'];
            }

            $task = $exec['task'];
            $maintId = $exec['maintId'];
            AuditLogger::recordTrigger($username, $template['name'], (int) $task['id'], $dryRun, $device, null, 1);

            return response()->json([
                'ok' => true,
                'task' => $task,
                'maintenance_schedule_id' => $maintId,
                'maintenance_minutes' => $maintId !== null ? $maintMinutes : 0,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to trigger Semaphore task.', 502, ['action' => 'runDevice', 'device_id' => $device->device_id]);
        }
    }

    public function runGroup(DeviceGroup $group, Request $request, TaskService $service, MaintenanceService $maintenance, RunRecordStore $runs): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        if ((bool) config('semaphore.read_only_mode', false)) {
            return response()->json(['ok' => false, 'error' => 'Semaphore plugin is currently in Read-Only Mode. Execution is disabled.'], 423);
        }
        Gate::authorize('update', Device::class);

        $user = $request->user();
        $accessible = DeviceGroup::query()->hasAccess($user)->where('id', $group->id)->exists();
        abort_unless($accessible, 403);

        $projectId = $this->requestedProject($request);
        $templateId = (int) $request->input('template_id', 0);
        $dryRun = (bool) $request->boolean('dry_run', false);
        $diff = (bool) $request->boolean('diff', false);
        $debug = (bool) $request->boolean('debug', false);
        $note = is_string($request->input('note')) ? $request->input('note') : null;
        $tags = is_string($request->input('tags')) ? $request->input('tags') : null;
        $skipTags = is_string($request->input('skip_tags')) ? $request->input('skip_tags') : null;
        $gitBranch = is_string($request->input('git_branch')) ? $request->input('git_branch') : null;
        $survey = is_array($request->input('survey')) ? $request->input('survey') : [];
        $confirmText = is_string($request->input('confirm_text')) ? trim($request->input('confirm_text')) : '';
        $dryRunBypass = $dryRun && SemaphorePolicy::isDryRunBypassAllowed($templateId);
        $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));

        try {
            $parsedIds = SemaphorePolicy::parseSelectedDeviceIds($request->input('selected_device_ids'), false);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        $selectedFilter = $parsedIds !== null ? array_fill_keys($parsedIds, true) : null;

        $excludeInMaint = $request->has('exclude_in_maintenance')
            ? (bool) $request->boolean('exclude_in_maintenance', false)
            : (bool) config('semaphore.exclude_in_maintenance', false);

        $candidates = [];
        $devices = $group->devices()->get(['devices.device_id', 'hostname', 'ip', 'os', 'hardware']);
        foreach ($devices as $dev) {
            if (! Gate::forUser($user)->allows('update', $dev)) {
                continue;
            }
            if ($selectedFilter !== null && ! isset($selectedFilter[(int) $dev->device_id])) {
                continue;
            }
            $target = SemaphorePolicy::deviceTarget($dev);
            if ($target !== null) {
                $candidates[] = [
                    'device_id' => (int) $dev->device_id,
                    'hostname' => (string) $dev->hostname,
                    'os' => (string) ($dev->os ?? ''),
                    'hardware' => (string) ($dev->hardware ?? ''),
                    'target' => $target,
                    'maintenance_state' => $maintenance->deviceMaintenanceState($dev),
                ];
            }
        }
        if ($candidates === []) {
            return response()->json(['ok' => false, 'error' => 'No authorized target devices selected in this LibreNMS group.'], 422);
        }

        try {
            $resolvedProject = $service->resolveProjectId($projectId);
            $template = $this->findTemplate($service, $templateId, $resolvedProject);
            $policy = TemplatePolicyService::resolveEffectivePolicy(
                $templateId,
                (string) $template['name'],
                app(TemplatePolicyStore::class)->findForTemplate($resolvedProject, $templateId)
            );
            // Use the exact same dry-run bypass rule as PolicyGuard and ExecutionOrchestrator.
            $dryRunBypass = $dryRun && ! empty($policy['safe_dry_run']) && SemaphorePolicy::isDryRunBypassAllowed($templateId);
            $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));
            $decision = app(PolicyGuard::class)->evaluate(new PolicyContext(
                templateId: $templateId,
                templateName: (string) $template['name'],
                policy: $policy,
                devices: $candidates,
                operation: PolicyContext::OP_RUN,
                dryRun: $dryRun,
                maintenanceMinutes: $maintMinutes,
                confirmText: $confirmText,
                confirmExpected: (string) $group->name,
                user: $user,
                survey: $survey,
                excludeInMaintenance: $excludeInMaint,
            ));
            if (! $decision->allowed) {
                return $decision->toJsonResponse();
            }
            $eval = $decision->details['maintenance'];
            $targets = array_values(array_unique(array_map(static fn (array $c): string => $c['target'], $eval['eligible'])));
            if ($targets === []) {
                return response()->json(['ok' => false, 'error' => 'All selected switches were excluded because they are currently in a LibreNMS maintenance window.'], 422);
            }

            $username = (string) ($user?->username ?: 'user');
            $userId = (int) ($user?->user_id ?? 0);
            $eligibleDeviceIds = array_values(array_unique(array_map(static fn (array $c): int => (int) $c['device_id'], $eval['eligible'])));
            $scopeSuffix = $selectedFilter !== null ? " ({$this->pluralHosts(count($targets))} selected)" : '';

            $exec = $this->executeWithMaintenance(
                $service,
                $maintenance,
                $runs,
                $resolvedProject,
                $template,
                $targets,
                $eligibleDeviceIds,
                $eval['uncoveredIds'],
                $maintMinutes,
                $userId,
                $username,
                $dryRun,
                $debug,
                $note,
                "group {$group->name}{$scopeSuffix}",
                $diff,
                $tags,
                $skipTags,
                $gitBranch,
                $survey,
                null,
                PolicyContext::OP_RUN,
                $confirmText,
                (string) $group->name,
            );
            if ($exec['errorResponse'] !== null) {
                return $exec['errorResponse'];
            }

            $task = $exec['task'];
            $maintId = $exec['maintId'];
            AuditLogger::recordTrigger($username, $template['name'], (int) $task['id'], $dryRun, null, (string) $group->name, count($targets));

            return response()->json([
                'ok' => true,
                'task' => $task,
                'hostCount' => count($targets),
                'excludedHosts' => $eval['excluded'],
                'maintenance_schedule_id' => $maintId,
                'maintenance_minutes' => $maintId !== null ? $maintMinutes : 0,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to trigger group Semaphore task.', 502, ['action' => 'runGroup', 'group_id' => $group->id]);
        }
    }

    public function runAdhoc(Request $request, TaskService $service, MaintenanceService $maintenance, RunRecordStore $runs): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        if ((bool) config('semaphore.read_only_mode', false)) {
            return response()->json(['ok' => false, 'error' => 'Semaphore plugin is currently in Read-Only Mode. Execution is disabled.'], 423);
        }
        Gate::authorize('update', Device::class);

        $user = $request->user();
        $projectId = $this->requestedProject($request);
        $templateId = (int) $request->input('template_id', 0);
        $dryRun = (bool) $request->boolean('dry_run', false);
        $diff = (bool) $request->boolean('diff', false);
        $debug = (bool) $request->boolean('debug', false);
        $note = is_string($request->input('note')) ? $request->input('note') : null;
        $tags = is_string($request->input('tags')) ? $request->input('tags') : null;
        $skipTags = is_string($request->input('skip_tags')) ? $request->input('skip_tags') : null;
        $gitBranch = is_string($request->input('git_branch')) ? $request->input('git_branch') : null;
        $survey = is_array($request->input('survey')) ? $request->input('survey') : [];
        $confirmText = is_string($request->input('confirm_text')) ? trim($request->input('confirm_text')) : '';
        $dryRunBypass = $dryRun && SemaphorePolicy::isDryRunBypassAllowed($templateId);
        $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));

        try {
            $ids = SemaphorePolicy::parseSelectedDeviceIds($request->input('selected_device_ids'), true) ?? [];
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        $excludeInMaint = $request->has('exclude_in_maintenance')
            ? (bool) $request->boolean('exclude_in_maintenance', false)
            : (bool) config('semaphore.exclude_in_maintenance', false);

        $candidates = [];
        $devices = Device::query()->hasAccess($user)->whereIn('device_id', $ids)->get(['device_id', 'hostname', 'ip', 'os', 'hardware']);
        foreach ($devices as $dev) {
            if (! Gate::forUser($user)->allows('update', $dev)) {
                continue;
            }
            $target = SemaphorePolicy::deviceTarget($dev);
            if ($target !== null) {
                $candidates[] = [
                    'device_id' => (int) $dev->device_id,
                    'hostname' => (string) $dev->hostname,
                    'os' => (string) ($dev->os ?? ''),
                    'hardware' => (string) ($dev->hardware ?? ''),
                    'target' => $target,
                    'maintenance_state' => $maintenance->deviceMaintenanceState($dev),
                ];
            }
        }
        if ($candidates === []) {
            return response()->json(['ok' => false, 'error' => 'No authorized target devices selected.'], 422);
        }

        try {
            $resolvedProject = $service->resolveProjectId($projectId);
            $template = $this->findTemplate($service, $templateId, $resolvedProject);
            $policy = TemplatePolicyService::resolveEffectivePolicy(
                $templateId,
                (string) $template['name'],
                app(TemplatePolicyStore::class)->findForTemplate($resolvedProject, $templateId)
            );
            // Use the exact same dry-run bypass rule as PolicyGuard and ExecutionOrchestrator.
            $dryRunBypass = $dryRun && ! empty($policy['safe_dry_run']) && SemaphorePolicy::isDryRunBypassAllowed($templateId);
            $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));
            $decision = app(PolicyGuard::class)->evaluate(new PolicyContext(
                templateId: $templateId,
                templateName: (string) $template['name'],
                policy: $policy,
                devices: $candidates,
                operation: PolicyContext::OP_RUN,
                dryRun: $dryRun,
                maintenanceMinutes: $maintMinutes,
                confirmText: $confirmText,
                confirmExpected: 'CONFIRM',
                user: $user,
                survey: $survey,
                excludeInMaintenance: $excludeInMaint,
            ));
            if (! $decision->allowed) {
                return $decision->toJsonResponse();
            }
            $eval = $decision->details['maintenance'];
            $targets = array_values(array_unique(array_map(static fn (array $c): string => $c['target'], $eval['eligible'])));
            if ($targets === []) {
                return response()->json(['ok' => false, 'error' => 'All selected switches were excluded because they are currently in a LibreNMS maintenance window.'], 422);
            }

            $username = (string) ($user?->username ?: 'user');
            $userId = (int) ($user?->user_id ?? 0);
            $eligibleDeviceIds = array_values(array_unique(array_map(static fn (array $c): int => (int) $c['device_id'], $eval['eligible'])));

            $exec = $this->executeWithMaintenance(
                $service,
                $maintenance,
                $runs,
                $resolvedProject,
                $template,
                $targets,
                $eligibleDeviceIds,
                $eval['uncoveredIds'],
                $maintMinutes,
                $userId,
                $username,
                $dryRun,
                $debug,
                $note,
                "ad-hoc ({$this->pluralHosts(count($targets))})",
                $diff,
                $tags,
                $skipTags,
                $gitBranch,
                $survey,
                null,
                PolicyContext::OP_RUN,
                $confirmText,
                'CONFIRM',
            );
            if ($exec['errorResponse'] !== null) {
                return $exec['errorResponse'];
            }

            $task = $exec['task'];
            $maintId = $exec['maintId'];
            AuditLogger::recordTrigger($username, $template['name'], (int) $task['id'], $dryRun, null, 'ad-hoc selection', count($targets));

            return response()->json([
                'ok' => true,
                'task' => $task,
                'hostCount' => count($targets),
                'excludedHosts' => $eval['excluded'],
                'maintenance_schedule_id' => $maintId,
                'maintenance_minutes' => $maintId !== null ? $maintMinutes : 0,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Semaphore API request failed.', 502, ['controller' => 'SemaphoreTaskController']);
        }
    }

    public function rediscover(Device $device, Request $request): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', $device);

        $device->last_discovered = null;
        $saved = $device->save();
        if ($saved) {
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordRediscover($username, $device);
        }

        return response()->json([
            'ok' => $saved,
            'message' => $saved
                ? "Scheduled LibreNMS discovery for {$device->hostname}. OS/firmware details will refresh on the next discovery cycle."
                : 'Failed to schedule LibreNMS discovery.',
        ], $saved ? 200 : 500);
    }

    public function endMaintenance(int $schedule, Request $request, MaintenanceService $maintenance, RunRecordStore $runs, TaskAuthorizationService $taskAuth): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        $user = $request->user();
        $res = $maintenance->endScheduleAuthorized($schedule, $user, $runs, $taskAuth);
        if ($res['ok']) {
            $username = (string) ($user?->username ?: 'user');
            AuditLogger::recordResourceChange($username, 'ended early', 'maintenance_window', $schedule);
        }

        return response()->json([
            'ok' => $res['ok'],
            'message' => $res['message'],
            'error' => $res['ok'] ? null : $res['message'],
        ], $res['status']);
    }

    public function history(Request $request, TaskService $service, TaskAuthorizationService $taskAuth, RunRecordStore $runs): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $user = $request->user();
        $device = null;
        $rawDevice = $request->query('device');
        if (is_scalar($rawDevice) && ctype_digit((string) $rawDevice) && (int) $rawDevice > 0) {
            $device = Device::findOrFail((int) $rawDevice);
            Gate::authorize('view', $device);
        }

        try {
            $projectId = $service->resolveProjectId($this->requestedProject($request));
            $templates = $service->templates($projectId);
            $rawAll = $service->recentTasks($templates, 40, $projectId);
            $allTasks = $taskAuth->filterVisibleTasks($user, $projectId, $rawAll);
            $taskIds = array_values(array_filter(array_map(static fn (array $t): int => (int) ($t['id'] ?? 0), $allTasks)));
            $runMap = $runs->findManyByTasks($projectId, $taskIds);
            $allTasks = RunRecordStore::attachValidationMeta($allTasks, $runMap);
            $deviceTasks = $device !== null ? TaskService::tasksForDevice($device, $allTasks, $runMap) : $allTasks;
            $runningCount = 0;
            foreach ($deviceTasks as $t) {
                if (in_array($t['status'] ?? '', ['running', 'waiting'], true)) {
                    $runningCount++;
                }
            }

            return response()->json([
                'ok' => true,
                'deviceTasks' => $deviceTasks,
                'allTasks' => $allTasks,
                'runningCount' => $runningCount,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Semaphore API request failed.', 502, ['controller' => 'SemaphoreTaskController']);
        }
    }

    public function show(int $task, Request $request, TaskService $service, TaskAuthorizationService $taskAuth, RunRecordStore $runs): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $rawAfter = $request->query('after');
            $afterLine = (is_scalar($rawAfter) && ctype_digit((string) $rawAfter)) ? (int) $rawAfter : 0;
            $proj = $service->resolveProjectId($this->requestedProject($request));
            $data = $service->taskWithOutput($task, $proj, $afterLine);
            if (! $taskAuth->canViewTask($request->user(), $data['task'])) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to view logs for this task.'], 403);
            }
            $runRec = $runs->findByTask($proj, $task);
            $validationState = $runRec !== null ? (string) ($runRec['validation_state'] ?? 'not_run') : 'not_run';
            $finishedAt = $runRec !== null && is_string($runRec['finished_at'] ?? null) ? $runRec['finished_at'] : null;
            if ($runRec !== null && ! empty($runRec['run_uuid'])) {
                $lockService = app(DeviceLockService::class);
                $lockTtl = max(60, min(7200, (int) config('semaphore.lock_ttl_seconds', 1800)));
                if (! empty($data['terminal'])) {
                    $taskEnd = is_string($data['task']['end'] ?? null) ? $data['task']['end'] : null;
                    $final = app(PostRunValidationService::class)->finalizeTerminalRun(
                        $runRec,
                        (string) ($data['task']['status'] ?? 'finished'),
                        $taskEnd
                    );
                    if ($final['validationQueued']) {
                        $validationState = DeviceStateSnapshotService::OUTCOME_VALIDATION_PENDING;
                    }
                    if ($final['finishedAt'] !== null) {
                        $finishedAt = $final['finishedAt'];
                    }
                } else {
                    $lockService->renew($runRec['device_ids'], (string) $runRec['run_uuid'], $lockTtl);
                }
            }

            $oxidizedChanges = [];
            if ($runRec !== null && ! empty($runRec['oxidized_revisions']) && (new OxidizedService())->isEnabled()) {
                $oxidizedChanges = OxidizedService::extractChangedSummary($runRec['oxidized_revisions']);
            }

            return response()->json(['ok' => true] + $data + [
                'hasBeforeSnapshot' => $runRec !== null && is_array($runRec['before_snapshot'] ?? null) && $runRec['before_snapshot'] !== [],
                'validationState' => $validationState,
                'validationFinishedAt' => $finishedAt,
                'validation' => $runRec['validation_result'] ?? null,
                'oxidizedChanges' => $oxidizedChanges,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Semaphore API request failed.', 502, ['controller' => 'SemaphoreTaskController']);
        }
    }

    /**
     * 3.3 Pre-flight readiness check across a single device, LibreNMS group, or ad-hoc device list.
     */
    public function preflight(
        Request $request,
        TaskService $service,
        MaintenanceService $maintenance,
        DeviceStateSnapshotService $snapshots,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        $user = $request->user();
        $templateId = (int) $request->input('template_id', 0);
        $dryRun = (bool) $request->boolean('dry_run', false);
        $dryRunBypass = $dryRun && SemaphorePolicy::isDryRunBypassAllowed($templateId);
        $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));
        $includeSsh = (bool) $request->boolean('check_ssh', (bool) config('semaphore.preflight_ssh', false));

        try {
            $resolvedTargets = $this->resolveAuthorizedTargetModels(
                $request,
                ['devices.device_id', 'hostname', 'ip', 'status', 'disabled', 'os', 'version', 'last_polled']
            );
            $deviceModels = $resolvedTargets['devices'];
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        if ($deviceModels === []) {
            return response()->json(['ok' => false, 'error' => 'No authorized target devices found for pre-flight check.'], 422);
        }

        try {
            $proj = $service->resolveProjectId($this->requestedProject($request));
            $template = $this->findTemplate($service, $templateId, $proj);
            $targets = [];
            foreach ($deviceModels as $dev) {
                $target = SemaphorePolicy::deviceTarget($dev);
                if ($target === null) {
                    continue;
                }
                $targets[] = [
                    'device_id' => (int) $dev->device_id,
                    'hostname' => (string) $dev->hostname,
                    'target' => $target,
                    'ip' => SemaphorePolicy::deviceIp($dev),
                    'maintenance_state' => $maintenance->deviceMaintenanceState($dev),
                ];
            }
            if ($targets === []) {
                return response()->json(['ok' => false, 'error' => 'No devices have a valid Ansible target hostname or IP.'], 422);
            }

            $captured = $snapshots->captureForDevices($deviceModels);
            $oxidized = new OxidizedService();
            if ($oxidized->isEnabled() && count($deviceModels) <= 25) {
                $maxAge = max(1, (int) config('semaphore.oxidized_max_age_hours', 24));
                foreach ($deviceModels as $dm) {
                    $did = (int) $dm->device_id;
                    $fresh = $oxidized->checkBackupFreshness((string) $dm->hostname, $maxAge);
                    if (isset($captured[$did])) {
                        $captured[$did]['oxidized_fresh'] = $fresh['fresh'];
                        $captured[$did]['oxidized_status'] = $fresh['status'];
                    }
                }
            }
            $recent = $service->recentTasks([$template], 40, $proj);
            $required = PreflightService::requiredChecksForTemplate($templateId, (bool) $template['requiresConfirm']);
            $report = PreflightService::evaluate($targets, $captured, $recent, $required, $maintMinutes, 10.0, $includeSsh);

            return response()->json(['ok' => true, 'template' => $template['name']] + $report);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Pre-flight check failed.', 502, ['action' => 'preflight']);
        }
    }

    /**
     * Dry-evaluate a proposed run for the Review step (Findings A2 & C2).
     * Calls PolicyGuard, PreflightService, and read-only DeviceLockService::activeLocksFor()
     * WITHOUT acquiring locks, creating maintenance windows, or executing Semaphore.
     */
    public function evaluate(
        Request $request,
        TaskService $service,
        MaintenanceService $maintenance,
        DeviceStateSnapshotService $snapshots,
        DeviceLockService $locks,
        TemplatePolicyStore $policyStore,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        $user = $request->user();
        $templateId = (int) $request->input('template_id', 0);
        $dryRun = (bool) $request->boolean('dry_run', false);
        $diff = (bool) $request->boolean('diff', false);
        $gitBranch = is_string($request->input('git_branch')) ? trim($request->input('git_branch')) : '';
        $tags = is_string($request->input('tags')) ? trim($request->input('tags')) : '';
        $skipTags = is_string($request->input('skip_tags')) ? trim($request->input('skip_tags')) : '';
        $confirmText = is_string($request->input('confirm_text')) ? trim($request->input('confirm_text')) : '';
        $rawSurvey = is_array($request->input('survey')) ? $request->input('survey') : [];

        try {
            $resolvedTargets = $this->resolveAuthorizedTargetModels(
                $request,
                ['devices.device_id', 'hostname', 'ip', 'status', 'disabled', 'os', 'hardware', 'version', 'last_polled']
            );
            $deviceModels = $resolvedTargets['devices'];
            $confirmExpected = $resolvedTargets['confirmExpected'];

            if ($deviceModels === []) {
                return response()->json(['ok' => false, 'error' => 'No authorized target devices found for review.'], 422);
            }

            $proj = $service->resolveProjectId($this->requestedProject($request));
            $template = $this->findTemplate($service, $templateId, $proj);
            $policy = TemplatePolicyService::resolveEffectivePolicy(
                $templateId,
                (string) $template['name'],
                $policyStore->findForTemplate($proj, $templateId)
            );
            // Use the exact same dry-run bypass rule as PolicyGuard and ExecutionOrchestrator.
            $dryRunBypass = $dryRun && ! empty($policy['safe_dry_run']) && SemaphorePolicy::isDryRunBypassAllowed($templateId);
            $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));
            $survey = SemaphorePolicy::validateSurveyVars($template['surveyVars'] ?? [], $rawSurvey);

            $guardDevices = [];
            $preflightTargets = [];
            $targetDevicesOut = [];
            $deviceIds = [];
            foreach ($deviceModels as $dm) {
                $target = SemaphorePolicy::deviceTarget($dm);
                if ($target === null) {
                    continue;
                }
                $did = (int) $dm->device_id;
                $deviceIds[] = $did;
                $maintState = $maintenance->deviceMaintenanceState($dm);
                $guardDevices[] = [
                    'device_id' => $did,
                    'hostname' => (string) $dm->hostname,
                    'os' => (string) ($dm->os ?? ''),
                    'hardware' => (string) ($dm->hardware ?? ''),
                    'target' => $target,
                    'maintenance_state' => $maintState,
                ];
                $preflightTargets[] = [
                    'device_id' => $did,
                    'hostname' => (string) $dm->hostname,
                    'target' => $target,
                    'ip' => SemaphorePolicy::deviceIp($dm),
                    'maintenance_state' => $maintState,
                ];
                $targetDevicesOut[] = [
                    'device_id' => $did,
                    'hostname' => (string) $dm->hostname,
                    'target' => $target,
                    'os' => (string) ($dm->os ?? ''),
                ];
            }

            if ($deviceIds === []) {
                return response()->json(['ok' => false, 'error' => 'No devices have a valid Ansible target hostname or IP.'], 422);
            }

            // Evaluate PolicyGuard without confirmation text first so we can report compatibility/maintenance independently.
            $guard = new PolicyGuard();
            $compatDecision = $guard->evaluate(new PolicyContext(
                templateId: $templateId,
                templateName: (string) $template['name'],
                policy: $policy,
                devices: $guardDevices,
                operation: PolicyContext::OP_RUN,
                dryRun: $dryRun,
                maintenanceMinutes: $maintMinutes,
                confirmText: $confirmExpected, // bypass interactive confirm to inspect other guards separately
                confirmExpected: $confirmExpected,
                user: $user,
                survey: $survey,
            ));

            $confirmRequired = ! empty($policy['requires_confirm']) && ! $dryRunBypass;
            $approvalRequired = ! empty($policy['require_approval']) && ! $dryRunBypass;
            $riskLevel = strtolower((string) ($policy['risk_level'] ?? 'medium'));
            $rbacBlockedMsg = null;
            if ((bool) config('semaphore.rbac_enabled', false)) {
                $rbacService = new AutomationRbacService();
                $roleRec = $rbacService->findForUser((int) ($user->user_id ?? 0));
                if ($roleRec === null) {
                    $rbacBlockedMsg = 'Granular RBAC is enabled and your user has no assigned automation role.';
                } else {
                    $action = AutomationRbacService::actionForRiskLevel($riskLevel);
                    $evalRbac = AutomationRbacService::evaluate($roleRec['role'], $action, $roleRec['scope'], [
                        'project_id' => $proj,
                        'risk_level' => $riskLevel,
                    ]);
                    if ($evalRbac['decision'] === 'deny') {
                        $rbacBlockedMsg = $evalRbac['reason'];
                    } elseif ($evalRbac['decision'] === 'approval' && ! $dryRunBypass) {
                        $approvalRequired = true;
                    }
                }
            }
            $requiredApprovals = max(1, (int) ($policy['required_approvals'] ?? ($riskLevel === 'critical' ? 2 : 1)));
            $ticketRequired = (bool) config('semaphore.servicenow_require_ticket', false)
                && in_array($riskLevel, ['high', 'critical'], true)
                && ! $dryRunBypass;

            // Pre-flight check (read-only)
            $captured = $snapshots->captureForDevices($deviceModels);
            $recent = $service->recentTasks([$template], 40, $proj);
            $requiredChecks = PreflightService::requiredChecksForTemplate($templateId, ! empty($policy['requires_confirm']));
            $pfReport = PreflightService::evaluate($preflightTargets, $captured, $recent, $requiredChecks, $maintMinutes, 10.0, (bool) config('semaphore.preflight_ssh', false));
            $pfEnforce = (bool) config('semaphore.preflight_enforce', false);

            // Device lock check (read-only)
            $activeLocks = $locks->activeLocksFor($deviceIds);
            $busyHosts = [];
            foreach ($targetDevicesOut as $td) {
                if (isset($activeLocks[$td['device_id']])) {
                    $busyHosts[] = $td['hostname'];
                }
            }

            $checks = [];
            // 1. Compatible
            $compatBlock = ! $compatDecision->allowed && str_starts_with($compatDecision->code, 'compat_');
            $parallelBlock = ! $compatDecision->allowed && $compatDecision->code === 'max_parallel_exceeded';
            $checks[] = [
                'key' => 'compatible',
                'label' => 'Compatible',
                'status' => ($compatBlock || $parallelBlock) ? 'block' : 'ok',
                'detail' => ($compatBlock || $parallelBlock)
                    ? $compatDecision->message
                    : 'Template matches OS/model and batch size policies.',
            ];

            // 2. Pre-flight
            $pfBlocked = ! empty($pfReport['blockers']);
            $pfWarn = ! empty($pfReport['warnings']);
            $pfCount = is_array($pfReport['blockers'] ?? null) ? count($pfReport['blockers']) : 0;
            $checks[] = [
                'key' => 'preflight',
                'label' => 'Pre-flight',
                'status' => $pfBlocked ? ($pfEnforce ? 'block' : 'warn') : ($pfWarn ? 'warn' : 'ok'),
                'detail' => $pfBlocked
                    ? "{$pfCount} blocker(s) found".($pfEnforce ? ' (enforced)' : ' (warning only)')
                    : ($pfWarn ? 'Warnings detected; no blockers.' : 'All readiness checks passed.'),
            ];

            // 3. Device free (no active lock)
            $checks[] = [
                'key' => 'lock',
                'label' => 'Device free',
                'status' => $busyHosts !== [] ? 'block' : 'ok',
                'detail' => $busyHosts !== []
                    ? 'Locked by active run: '.implode(', ', $busyHosts)
                    : 'No active automation locks on target(s).',
            ];

            // 4. Maintenance
            $maintBlock = ! $compatDecision->allowed && in_array($compatDecision->code, ['maintenance_required', 'maintenance_unknown'], true);
            $checks[] = [
                'key' => 'maintenance',
                'label' => 'Maintenance',
                'status' => $maintBlock ? 'block' : 'ok',
                'detail' => $maintBlock
                    ? $compatDecision->message
                    : ($maintMinutes > 0
                        ? "Auto-maintenance window: {$maintMinutes} min."
                        : ($dryRunBypass ? 'Skipped for reviewed dry run.' : 'No additional window required.')),
            ];

            // 5. Approval
            $checks[] = [
                'key' => 'approval',
                'label' => 'Approval',
                'status' => $approvalRequired ? 'warn' : 'ok',
                'detail' => $approvalRequired
                    ? "Requires {$requiredApprovals} approval(s) before execution (".strtoupper((string) ($policy['risk_level'] ?? 'high')).').'
                    : ($dryRunBypass ? 'Skipped for reviewed dry run.' : 'Not required for this template.'),
            ];

            // 6. Change impact
            $autoVal = (bool) config('semaphore.auto_validation', true);
            $checks[] = [
                'key' => 'impact',
                'label' => 'Change impact',
                'status' => 'ok',
                'detail' => $dryRun
                    ? 'Skipped for dry-run (--check) executions.'
                    : ($autoVal ? 'Automatic before/after validation will run after completion.' : 'Manual re-validation available after completion.'),
            ];

            // 7. Granular RBAC check (only emitted when enabled)
            if ($rbacBlockedMsg !== null) {
                $checks[] = [
                    'key' => 'rbac',
                    'label' => 'RBAC',
                    'status' => 'block',
                    'detail' => $rbacBlockedMsg,
                ];
            }

            // Build summary sentence using survey labels
            $surveyLabels = [];
            foreach (is_array($template['surveyVars'] ?? null) ? $template['surveyVars'] : [] as $sv) {
                if (is_array($sv) && isset($sv['name'])) {
                    $surveyLabels[(string) $sv['name']] = trim((string) ($sv['title'] ?? $sv['label'] ?? $sv['name']));
                }
            }
            $paramsHash = ChangeApprovalService::computeCanonicalParamsHash([
                'project_id' => $proj,
                'template_id' => $templateId,
                'device_ids' => $deviceIds,
                'dry_run' => $dryRun,
                'diff' => $diff,
                'tags' => $tags,
                'skip_tags' => $skipTags,
                'git_branch' => $gitBranch,
                'survey' => $survey,
            ]);

            $hasHardBlock = false;
            foreach ($checks as $c) {
                if ($c['status'] === 'block') {
                    $hasHardBlock = true;
                    break;
                }
            }

            $readOnly = (bool) config('semaphore.read_only_mode', false);
            $confirmMismatch = $confirmRequired && ! $approvalRequired && $confirmText !== '' && ! hash_equals($confirmExpected, $confirmText);

            return response()->json([
                'ok' => true,
                'project_id' => $proj,
                'template_id' => $templateId,
                'template_name' => (string) $template['name'],
                'risk_level' => (string) ($policy['risk_level'] ?? 'low'),
                'can_run' => ! $readOnly && ! $hasHardBlock && ! $approvalRequired && ! $confirmMismatch,
                'read_only' => $readOnly,
                'approval_required' => $approvalRequired,
                'required_approvals' => $requiredApprovals,
                'ticket_required' => $ticketRequired,
                'confirm_required' => $confirmRequired,
                'confirm_expected' => $confirmExpected,
                'dry_run_allowed' => ! $readOnly,
                'safe_dry_run' => ! empty($policy['safe_dry_run']),
                'params_hash' => $paramsHash,
                'survey' => $survey,
                'survey_labels' => $surveyLabels,
                'target_devices' => $targetDevicesOut,
                'checks' => $checks,
                'preflight' => $pfReport,
                'maintenance_minutes' => $maintMinutes,
                'git_branch' => $gitBranch,
                'tags' => $tags,
                'skip_tags' => $skipTags,
                'dry_run' => $dryRun,
                'diff' => $diff,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to evaluate run readiness.', 502, ['action' => 'evaluate']);
        }
    }

    /**
     * 3.4 Automatic post-flight validation: capture after-state snapshot from LibreNMS,
     * diff against the pre-run snapshot stored in `semaphore_runs`, and persist the result.
     */
    public function validateTask(
        int $task,
        Request $request,
        TaskService $service,
        TaskAuthorizationService $taskAuth,
        RunRecordStore $runs,
        DeviceStateSnapshotService $snapshots,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $proj = $service->resolveProjectId($this->requestedProject($request));
            $meta = $service->taskMetadata($task, $proj);
            if (! $taskAuth->canViewTask($request->user(), $meta)) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to validate this task.'], 403);
            }

            $runRec = $runs->findByTask($proj, $task);
            if (! empty($meta['dry_run']) || ($runRec !== null && ($runRec['dry_run'] ?? null) === true)) {
                return response()->json([
                    'ok' => false,
                    'error' => 'Dry-run tasks are not validated.',
                ], 422);
            }
            if ($runRec === null || empty($runRec['before_snapshot']) || ! is_array($runRec['before_snapshot'])) {
                return response()->json([
                    'ok' => false,
                    'error' => 'No pre-execution LibreNMS snapshot was recorded for this task (only tasks triggered from LibreNMS v0.16.0+ have before/after snapshots).',
                ], 422);
            }

            $expFw = is_string($request->input('expected_firmware')) ? trim($request->input('expected_firmware')) : '';
            $actor = (string) ($request->user()?->username ?: 'user');
            $res = app(PostRunValidationService::class)->validateRunNow(
                $runRec,
                $expFw !== '' ? $expFw : null,
                $actor,
                true
            );
            $diff = $res['validation'];
            $oxidizedChanges = (new OxidizedService())->isEnabled()
                ? OxidizedService::extractChangedSummary($res['oxidizedRevisions'])
                : [];

            return response()->json([
                'ok' => true,
                'validation' => $diff,
                'validationState' => (string) ($diff['outcome'] ?? DeviceStateSnapshotService::OUTCOME_VALIDATION_FAILED),
                'oxidizedChanges' => $oxidizedChanges,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Post-flight validation failed.', 502, ['action' => 'validateTask', 'task_id' => $task]);
        }
    }

    /**
     * 4.3 Structured per-device JSON results (parsed from LIBRENMS_SEMAPHORE_RESULT markers
     * or Ansible PLAY RECAP + enriched with LibreNMS before/after snapshots & validation).
     */
    public function results(
        int $task,
        Request $request,
        TaskService $service,
        TaskAuthorizationService $taskAuth,
        RunRecordStore $runs,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $proj = $service->resolveProjectId($this->requestedProject($request));
            $data = $service->taskWithOutput($task, $proj, 0);
            if (! $taskAuth->canViewTask($request->user(), $data['task'])) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to view results for this task.'], 403);
            }

            $runRec = $runs->findByTask($proj, $task);
            $knownDevices = [];
            if ($runRec !== null && $runRec['device_ids'] !== []) {
                foreach (Device::query()->whereIn('device_id', $runRec['device_ids'])->get(['device_id', 'hostname', 'ip']) as $d) {
                    $knownDevices[] = [
                        'device_id' => (int) $d->device_id,
                        'hostname' => (string) $d->hostname,
                        'target' => SemaphorePolicy::deviceTarget($d) ?? (string) $d->hostname,
                    ];
                }
            }

            $structured = StructuredResultService::buildFromTaskOutput(
                (string) ($data['output'] ?? ''),
                $knownDevices,
                $runRec['before_snapshot'] ?? null,
                $runRec['after_snapshot'] ?? null,
                $runRec['validation_result'] ?? null
            );

            return response()->json([
                'ok' => true,
                'task_id' => $task,
                'run_uuid' => $runRec['run_uuid'] ?? null,
                'oxidized_revisions' => $runRec['oxidized_revisions'] ?? null,
            ] + $structured);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to build structured task results.', 502, ['action' => 'results', 'task_id' => $task]);
        }
    }

    /**
     * Explicitly persist structured per-device JSON results via POST (Finding A5:
     * keeps GET /tasks/{task}/results strictly side-effect free).
     */
    public function persistResults(
        int $task,
        Request $request,
        TaskService $service,
        TaskAuthorizationService $taskAuth,
        RunRecordStore $runs,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $proj = $service->resolveProjectId($this->requestedProject($request));
            $data = $service->taskWithOutput($task, $proj, 0);
            if (! $taskAuth->canViewTask($request->user(), $data['task'])) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to persist results for this task.'], 403);
            }

            $runRec = $runs->findByTask($proj, $task);
            if ($runRec === null) {
                return response()->json(['ok' => false, 'error' => 'No run record found for this task.'], 404);
            }

            $knownDevices = [];
            if ($runRec['device_ids'] !== []) {
                foreach (Device::query()->whereIn('device_id', $runRec['device_ids'])->get(['device_id', 'hostname', 'ip']) as $d) {
                    $knownDevices[] = [
                        'device_id' => (int) $d->device_id,
                        'hostname' => (string) $d->hostname,
                        'target' => SemaphorePolicy::deviceTarget($d) ?? (string) $d->hostname,
                    ];
                }
            }

            $structured = StructuredResultService::buildFromTaskOutput(
                (string) ($data['output'] ?? ''),
                $knownDevices,
                $runRec['before_snapshot'] ?? null,
                $runRec['after_snapshot'] ?? null,
                $runRec['validation_result'] ?? null
            );

            $persisted = false;
            if (! empty($data['terminal'])) {
                $runs->saveDeviceResults((int) $runRec['id'], $structured);
                $persisted = true;
            }

            return response()->json([
                'ok' => true,
                'persisted' => $persisted,
                'task_id' => $task,
                'run_uuid' => $runRec['run_uuid'] ?? null,
            ] + $structured);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to persist structured task results.', 502, ['action' => 'persistResults', 'task_id' => $task]);
        }
    }

    /**
     * 4.3 Retry ONLY the failed or unreachable devices from a previous task.
     */
    public function retryFailed(
        int $task,
        Request $request,
        TaskService $service,
        TaskAuthorizationService $taskAuth,
        MaintenanceService $maintenance,
        RunRecordStore $runs,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        if ((bool) config('semaphore.read_only_mode', false)) {
            return response()->json(['ok' => false, 'error' => 'Semaphore plugin is currently in Read-Only Mode.'], 423);
        }
        Gate::authorize('update', Device::class);

        try {
            $user = $request->user();
            $proj = $service->resolveProjectId($this->requestedProject($request));
            $data = $service->taskWithOutput($task, $proj, 0);
            if (! $taskAuth->canViewTask($user, $data['task'])) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to inspect this task.'], 403);
            }

            $runRec = $runs->findByTask($proj, $task);
            if ($runRec === null || ! array_key_exists('survey', $runRec) || $runRec['survey'] === null) {
                return response()->json([
                    'ok' => false,
                    'error' => 'Cannot safely retry this task because the original run parameters (survey values) were not recorded. Start a new run instead.',
                ], 422);
            }
            if (! empty($runRec['survey_has_secret'])) {
                return response()->json([
                    'ok' => false,
                    'error' => 'Cannot retry this task because it used a secret survey field that is not stored for security reasons. Start a new run instead.',
                ], 422);
            }

            $templateId = (int) ($runRec['template_id'] ?? ($data['task']['template_id'] ?? 0));
            $template = $this->findTemplate($service, $templateId, $proj);

            $knownDevices = [];
            if ($runRec['device_ids'] !== []) {
                foreach (Device::query()->whereIn('device_id', $runRec['device_ids'])->get(['device_id', 'hostname', 'ip']) as $d) {
                    $knownDevices[] = [
                        'device_id' => (int) $d->device_id,
                        'hostname' => (string) $d->hostname,
                        'target' => SemaphorePolicy::deviceTarget($d) ?? (string) $d->hostname,
                    ];
                }
            }

            $structured = StructuredResultService::buildFromTaskOutput((string) ($data['output'] ?? ''), $knownDevices);
            $failedIds = $structured['failedDeviceIds'];
            if ($failedIds === []) {
                return response()->json(['ok' => false, 'error' => 'No failed or unreachable devices were found in this task to retry.'], 422);
            }

            $targets = [];
            $authorizedIds = [];
            foreach (Device::query()->hasAccess($user)->whereIn('device_id', $failedIds)->get(['device_id', 'hostname', 'ip']) as $d) {
                if (! Gate::forUser($user)->allows('update', $d)) {
                    continue;
                }
                $tgt = SemaphorePolicy::deviceTarget($d);
                if ($tgt !== null) {
                    $targets[] = $tgt;
                    $authorizedIds[] = (int) $d->device_id;
                }
            }
            if ($targets === []) {
                return response()->json(['ok' => false, 'error' => 'You do not have update permission on any of the failed devices.'], 403);
            }

            $username = (string) ($user?->username ?: 'user');
            $userId = (int) ($user?->user_id ?? 0);
            $maintMins = SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));
            $confirmText = is_string($request->input('confirm_text')) ? trim($request->input('confirm_text')) : '';

            $exec = $this->executeWithMaintenance(
                $service,
                $maintenance,
                $runs,
                $proj,
                $template,
                $targets,
                $authorizedIds,
                $authorizedIds,
                $maintMins,
                $userId,
                $username,
                false,
                false,
                "Retry failed devices from task #{$task}",
                "retry-failed #{$task} ({$this->pluralHosts(count($targets))})",
                ! empty($runRec['diff']),
                $runRec['tags'] ?? null,
                $runRec['skip_tags'] ?? null,
                $runRec['git_ref'] ?? null,
                is_array($runRec['survey']) ? $runRec['survey'] : [],
                null,
                PolicyContext::OP_RETRY,
                $confirmText,
                'CONFIRM',
            );
            if ($exec['errorResponse'] !== null) {
                return $exec['errorResponse'];
            }

            AuditLogger::recordTrigger($username, (string) $template['name'], (int) $exec['task']['id'], false, null, "retry-failed #{$task}", count($targets));

            return response()->json([
                'ok' => true,
                'task' => $exec['task'],
                'retriedDeviceIds' => $authorizedIds,
                'hostCount' => count($targets),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Retry of failed devices failed.', 502, ['action' => 'retryFailed', 'task_id' => $task]);
        }
    }

    /**
     * 4.6 One-click Oxidized configuration diff between baseline and post-change revision.
     */
    public function oxidizedDiff(
        int $task,
        Request $request,
        TaskService $service,
        TaskAuthorizationService $taskAuth,
        RunRecordStore $runs,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $proj = $service->resolveProjectId($this->requestedProject($request));
            $meta = $service->taskMetadata($task, $proj);
            if (! $taskAuth->canViewTask($request->user(), $meta)) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to view config diffs for this task.'], 403);
            }

            $oxidized = new OxidizedService();
            if (! $oxidized->isEnabled()) {
                return response()->json(['ok' => false, 'error' => 'Oxidized integration is not configured (set SEMAPHORE_OXIDIZED_URL or enable Oxidized in LibreNMS).'], 422);
            }

            $runRec = $runs->findByTask($proj, $task);
            $revs = is_array($runRec['oxidized_revisions'] ?? null) ? $runRec['oxidized_revisions'] : [];
            $host = trim((string) $request->query('hostname', ''));
            if ($host === '' && $revs !== []) {
                $host = (string) array_key_first($revs);
            }
            if ($host === '' || ! isset($revs[$host])) {
                return response()->json(['ok' => false, 'error' => 'No Oxidized baseline revision was recorded for this device/task.'], 404);
            }

            $fromOid = trim((string) ($revs[$host]['before'] ?? ''));
            $toOid = trim((string) ($revs[$host]['after'] ?? ''));
            if ($toOid === '') {
                $latest = $oxidized->latestRevision($host);
                $toOid = $latest['oid'] ?? '';
            }
            if ($fromOid === '' || $toOid === '') {
                return response()->json(['ok' => false, 'error' => 'Both before and after Oxidized revisions are required to compute a diff.'], 422);
            }
            if ($fromOid === $toOid) {
                return response()->json(['ok' => true, 'hostname' => $host, 'from' => $fromOid, 'to' => $toOid, 'changed' => false, 'diff' => '']);
            }

            $dev = Device::query()->where('hostname', $host)->first();
            if ($dev !== null && ! Gate::allows('configBackupView', $dev)) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to view configuration diffs for this device.'], 403);
            }

            $diff = $oxidized->getDiff($host, $fromOid, $toOid);
            $redactedDiff = $diff !== null ? SemaphorePolicy::redactSensitiveOutput($diff) : '';

            return response()->json([
                'ok' => true,
                'hostname' => $host,
                'from' => $fromOid,
                'to' => $toOid,
                'changed' => trim($redactedDiff) !== '',
                'diff' => $redactedDiff,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to fetch Oxidized configuration diff.', 502, ['action' => 'oxidizedDiff', 'task_id' => $task]);
        }
    }

    public function download(int $task, Request $request, TaskService $service, TaskAuthorizationService $taskAuth): Response
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $data = $service->taskWithOutput($task, $this->requestedProject($request));
        abort_unless($taskAuth->canViewTask($request->user(), $data['task']), 403);

        $lines = array_map(static fn (array $row): string => (string) ($row['output'] ?? ''), $data['lines']);
        $header = sprintf(
            "# Semaphore Task #%d (%s) — status: %s — limit: %s\n\n",
            (int) ($data['task']['id'] ?? $task),
            (string) ($data['task']['template_name'] ?? ''),
            (string) ($data['task']['status'] ?? 'unknown'),
            (string) ($data['task']['limit'] ?? 'all')
        );

        return response($header.implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="semaphore-task-'.$task.'.log"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function stop(int $task, Request $request, TaskService $service, TaskAuthorizationService $taskAuth): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $proj = $service->resolveProjectId($this->requestedProject($request));
            $meta = $service->taskMetadata($task, $proj);
            if (! $taskAuth->canManageTask($request->user(), $meta)) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to stop this task.'], 403);
            }

            $service->stopTask($task, $proj);
            $runRec = app(RunRecordStore::class)->findByTask($proj, $task);
            if ($runRec !== null && ! empty($runRec['run_uuid'])) {
                app(PostRunValidationService::class)->finalizeTerminalRun($runRec, 'stopped');
            }
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordStop($username, $task);

            return response()->json(['ok' => true]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Semaphore API request failed.', 502, ['controller' => 'SemaphoreTaskController']);
        }
    }

    public function destroyTask(int $task, Request $request, TaskService $service, TaskAuthorizationService $taskAuth): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $proj = $service->resolveProjectId($this->requestedProject($request));
            $meta = $service->taskMetadata($task, $proj);
            if (! $taskAuth->canManageTask($request->user(), $meta)) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to delete this task.'], 403);
            }

            $service->deleteTask($task, $proj);
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordResourceChange($username, 'deleted', 'task', $task);

            return response()->json(['ok' => true, 'task_id' => $task]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Semaphore API request failed.', 502, ['controller' => 'SemaphoreTaskController']);
        }
    }

    public function stopTemplateTasks(int $template, Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        // Project-wide emergency cancellation affects all targets and engineers; restrict to LibreNMS admins.
        Gate::authorize('plugin.admin');

        try {
            $service->stopTemplateTasks($template, $this->requestedProject($request));
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordResourceChange($username, 'stopped all running tasks for', 'template', $template);

            return response()->json(['ok' => true, 'template_id' => $template]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Semaphore API request failed.', 502, ['controller' => 'SemaphoreTaskController']);
        }
    }

    public function storeSchedule(Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        // Semaphore cron schedules run unattended across the project inventory; restrict to LibreNMS admins.
        Gate::authorize('plugin.admin');

        $templateId = (int) $request->input('template_id', 0);
        $name = is_string($request->input('name')) ? $request->input('name') : '';
        $cron = is_string($request->input('cron')) ? $request->input('cron') : '';
        $active = (bool) $request->boolean('active', true);

        try {
            $schedule = $service->createSchedule($templateId, $name, $cron, $active, $this->requestedProject($request));
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordScheduleCreate($username, (int) $schedule['id'], (string) $schedule['name'], (string) $schedule['cron']);

            return response()->json(['ok' => true, 'schedule' => $schedule], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Semaphore API request failed.', 502, ['controller' => 'SemaphoreTaskController']);
        }
    }

    public function toggleSchedule(int $schedule, Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('plugin.admin');

        $active = (bool) $request->boolean('active', false);
        try {
            $service->setScheduleActive($schedule, $active, $this->requestedProject($request));
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordScheduleToggle($username, $schedule, $active);

            return response()->json(['ok' => true, 'active' => $active]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Semaphore API request failed.', 502, ['controller' => 'SemaphoreTaskController']);
        }
    }

    public function destroySchedule(int $schedule, Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('plugin.admin');

        try {
            $service->deleteSchedule($schedule, $this->requestedProject($request));
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordScheduleDelete($username, $schedule);

            return response()->json(['ok' => true]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Semaphore API request failed.', 502, ['controller' => 'SemaphoreTaskController']);
        }
    }

    public function templateTasks(int $template, Request $request, TaskService $service, TaskAuthorizationService $taskAuth): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $proj = $service->resolveProjectId($this->requestedProject($request));
            $tasks = $taskAuth->filterVisibleTasks($request->user(), $proj, $service->templateTasks($template, 15, $proj));

            return response()->json(['ok' => true, 'tasks' => $tasks]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Semaphore API request failed.', 502, ['controller' => 'SemaphoreTaskController']);
        }
    }

    public function projectBackup(Request $request, TaskService $service): Response
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('plugin.admin');

        $proj = $service->resolveProjectId($this->requestedProject($request));
        $backup = $service->projectBackup($proj);
        $json = json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $filename = 'semaphore-project-'.$proj.'-backup-'.gmdate('Ymd-His').'.json';

        return response(is_string($json) ? $json."\n" : "{}\n", 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Fail-closed maintenance scheduling + persistent RunRecord + compensating cleanup
     * on definitive Semaphore rejection (and safe preservation on ambiguous network timeout).
     *
     * @param array<string,mixed> $template
     * @param list<string> $targets
     * @param list<int> $allDeviceIds
     * @param list<int> $uncoveredIds
     * @param array<string,mixed> $survey
     * @return array{task:?array<string,mixed>,maintId:?int,errorResponse:?JsonResponse}
     */
    private function executeWithMaintenance(
        TaskService $service,
        MaintenanceService $maintenance,
        RunRecordStore $runs,
        int $projectId,
        array $template,
        array $targets,
        array $allDeviceIds,
        array $uncoveredIds,
        int $maintMinutes,
        int $userId,
        string $username,
        bool $dryRun,
        bool $debug,
        ?string $note,
        string $scopeLabel,
        bool $diff,
        ?string $tags,
        ?string $skipTags,
        ?string $gitBranch,
        array $survey,
        ?Device $auditDevice,
        string $operation = PolicyContext::OP_RUN,
        ?string $confirmText = null,
        ?string $confirmExpected = null,
    ): array {
        $req = request();
        $idempKey = is_string($req?->header('X-Idempotency-Key'))
            ? $req->header('X-Idempotency-Key')
            : (is_string($req?->input('idempotency_key')) ? $req->input('idempotency_key') : null);
        $changeTicket = is_string($req?->input('change_ticket')) ? trim($req->input('change_ticket')) : null;
        if ($changeTicket === '') {
            $changeTicket = null;
        }
        $approvalId = is_numeric($req?->input('approval_id')) ? (int) $req->input('approval_id') : null;

        return app(ExecutionOrchestrator::class)->execute(new ExecutionRequest(
            projectId: $projectId,
            template: $template,
            targets: $targets,
            allDeviceIds: $allDeviceIds,
            uncoveredIds: $uncoveredIds,
            maintenanceMinutes: $maintMinutes,
            userId: $userId,
            username: $username,
            dryRun: $dryRun,
            debug: $debug,
            note: $note,
            scopeLabel: $scopeLabel,
            diff: $diff,
            tags: $tags,
            skipTags: $skipTags,
            gitBranch: $gitBranch,
            survey: $survey,
            auditDevice: $auditDevice,
            changeTicket: $changeTicket,
            approvalId: $approvalId,
            // Never trust client-supplied approval_state; ExecutionOrchestrator verifies approval_id server-side (#3).
            approvalState: 'not_required',
            idempotencyKey: $idempKey,
            operation: $operation,
            confirmText: $confirmText,
            confirmExpected: $confirmExpected,
        ));
    }

    private function requestedProject(Request $request): ?int
    {
        $raw = $request->input('project_id', $request->query('project'));
        if (is_scalar($raw) && ctype_digit((string) $raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return null;
    }

    private function pluralHosts(int $count): string
    {
        return $count === 1 ? '1 host' : "{$count} hosts";
    }

    /**
     * Shared read-only target resolution for preflight() and evaluate().
     *
     * @param list<string> $columns
     * @return array{devices:list<Device>,confirmExpected:string}
     */
    private function resolveAuthorizedTargetModels(Request $request, array $columns): array
    {
        $user = $request->user();
        $deviceId = (int) $request->input('device_id', 0);
        $groupId = (int) $request->input('group_id', 0);
        $deviceModels = [];
        $confirmExpected = '';

        if ($deviceId > 0) {
            $dev = Device::findOrFail($deviceId);
            Gate::authorize('update', $dev);
            $deviceModels[] = $dev;
            $confirmExpected = (string) $dev->hostname;
        } elseif ($groupId > 0) {
            $group = DeviceGroup::findOrFail($groupId);
            abort_unless(DeviceGroup::query()->hasAccess($user)->where('id', $group->id)->exists(), 403);
            $confirmExpected = (string) $group->name;
            $parsedIds = SemaphorePolicy::parseSelectedDeviceIds($request->input('selected_device_ids'), false);
            $selectedFilter = $parsedIds !== null ? array_fill_keys($parsedIds, true) : null;
            foreach ($group->devices()->get($columns) as $dev) {
                if (! Gate::forUser($user)->allows('update', $dev)) {
                    continue;
                }
                if ($selectedFilter !== null && ! isset($selectedFilter[(int) $dev->device_id])) {
                    continue;
                }
                $deviceModels[] = $dev;
            }
        } else {
            $ids = SemaphorePolicy::parseSelectedDeviceIds($request->input('selected_device_ids') ?? $request->input('device_ids'), true) ?? [];
            $devCols = array_map(static fn (string $c): string => str_starts_with($c, 'devices.') ? substr($c, 8) : $c, $columns);
            foreach (Device::query()->hasAccess($user)->whereIn('device_id', $ids)->get($devCols) as $dev) {
                if (Gate::forUser($user)->allows('update', $dev)) {
                    $deviceModels[] = $dev;
                }
            }
            $confirmExpected = count($deviceModels) === 1
                ? (string) $deviceModels[0]->hostname
                : (string) count($deviceModels);
        }

        return ['devices' => $deviceModels, 'confirmExpected' => $confirmExpected];
    }

    /** @return array<string,mixed> */
    private function findTemplate(TaskService $service, int $templateId, int $projectId): array
    {
        if (! SemaphorePolicy::isTemplateAllowed($templateId)) {
            throw new InvalidArgumentException('Selected template is not allowed.');
        }
        foreach ($service->templates($projectId) as $tpl) {
            if ($tpl['id'] === $templateId) {
                return $tpl;
            }
        }
        throw new InvalidArgumentException('Selected template was not found in Semaphore.');
    }
}
