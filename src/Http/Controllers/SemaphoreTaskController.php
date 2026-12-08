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
use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreHttpException;
use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreTransportException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
use LibreNMS\Plugins\Semaphore\Services\AutomationRbacService;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\PreflightService;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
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
            $dryRunBypass = $dryRun && ! empty($policy['safe_dry_run']);
            $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));
            $requiresConfirm = ! empty($policy['requires_confirm']);
            $requireMaint = (bool) config('semaphore.require_maintenance', false) || ! empty($policy['require_maintenance']);

            $compat = TemplatePolicyService::checkCompatibility($policy, [[
                'device_id' => (int) $device->device_id,
                'hostname' => (string) $device->hostname,
                'os' => (string) ($device->os ?? ''),
                'hardware' => (string) ($device->hardware ?? ''),
            ]]);
            if (! $compat['compatible']) {
                $reason = $compat['incompatible'][0]['reason'] ?? 'Device is incompatible with this template policy.';

                return response()->json([
                    'ok' => false,
                    'error' => "Compatibility check failed for '{$device->hostname}': {$reason}",
                    'compatibility' => $compat,
                ], 422);
            }

            if ($requiresConfirm && ! $dryRunBypass && strcasecmp($confirmText, (string) $device->hostname) !== 0) {
                return response()->json([
                    'ok' => false,
                    'error' => "Confirmation required: type '{$device->hostname}' to run '{$template['name']}'.",
                ], 422);
            }

            $maintState = $maintenance->deviceMaintenanceState($device);
            $eval = MaintenanceService::evaluateTargets(
                [['device_id' => (int) $device->device_id, 'target' => $target, 'maintenance_state' => $maintState]],
                false,
                $requireMaint,
                $maintMinutes,
                $requiresConfirm || ! empty($policy['require_maintenance']),
                $dryRunBypass
            );
            if ($eval['blockedByUnknown']) {
                return response()->json([
                    'ok' => false,
                    'error' => "Could not determine LibreNMS maintenance status for '{$device->hostname}'; execution blocked until maintenance state can be verified.",
                ], 503);
            }
            if ($eval['blockedByRequire']) {
                return response()->json([
                    'ok' => false,
                    'error' => "LibreNMS Scheduled Maintenance required: '{$device->hostname}' is not in an active maintenance window. Select a Maintenance mode duration (15m–2h) or schedule maintenance in LibreNMS first.",
                ], 422);
            }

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
                $eval['uncoveredIds'],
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
                $device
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
            $dryRunBypass = $dryRun && ! empty($policy['safe_dry_run']);
            $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));
            $requiresConfirm = ! empty($policy['requires_confirm']);
            $requireMaint = (bool) config('semaphore.require_maintenance', false) || ! empty($policy['require_maintenance']);

            $eval = MaintenanceService::evaluateTargets(
                $candidates,
                $excludeInMaint,
                $requireMaint,
                $maintMinutes,
                $requiresConfirm || ! empty($policy['require_maintenance']),
                $dryRunBypass
            );
            if ($eval['blockedByUnknown']) {
                return response()->json([
                    'ok' => false,
                    'error' => 'Could not determine LibreNMS maintenance status for '.count($eval['unknownTargets']).' switch(es); group execution blocked until maintenance state can be verified.',
                ], 503);
            }
            $compat = TemplatePolicyService::checkCompatibility($policy, $eval['eligible']);
            if (! $compat['compatible']) {
                $msg = $compat['exceedsMaxParallel']
                    ? 'Selected targets ('.count($eval['eligible']).") exceed template max_parallel_hosts limit ({$compat['maxParallelHosts']})."
                    : 'Incompatible target device(s): '.implode('; ', array_map(
                        static fn (array $r): string => "{$r['hostname']} ({$r['reason']})",
                        array_slice($compat['incompatible'], 0, 5)
                    ));

                return response()->json(['ok' => false, 'error' => $msg, 'compatibility' => $compat], 422);
            }
            $targets = array_values(array_unique(array_map(static fn (array $c): string => $c['target'], $eval['eligible'])));
            if ($targets === []) {
                return response()->json(['ok' => false, 'error' => 'All selected switches were excluded because they are currently in a LibreNMS maintenance window.'], 422);
            }
            if ($eval['blockedByRequire']) {
                return response()->json([
                    'ok' => false,
                    'error' => 'LibreNMS Scheduled Maintenance required: '.count($eval['uncoveredIds']).' selected switch(es) are outside an active maintenance window. Select a Maintenance mode duration (15m–2h) first.',
                ], 422);
            }
            if ($requiresConfirm && ! $dryRunBypass && strcasecmp($confirmText, (string) $group->name) !== 0) {
                return response()->json([
                    'ok' => false,
                    'error' => "Confirmation required: type '{$group->name}' to run '{$template['name']}' on this group.",
                ], 422);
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
                null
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
            $dryRunBypass = $dryRun && ! empty($policy['safe_dry_run']);
            $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));
            $requiresConfirm = ! empty($policy['requires_confirm']);
            $requireMaint = (bool) config('semaphore.require_maintenance', false) || ! empty($policy['require_maintenance']);

            $eval = MaintenanceService::evaluateTargets(
                $candidates,
                $excludeInMaint,
                $requireMaint,
                $maintMinutes,
                $requiresConfirm || ! empty($policy['require_maintenance']),
                $dryRunBypass
            );
            if ($eval['blockedByUnknown']) {
                return response()->json([
                    'ok' => false,
                    'error' => 'Could not determine LibreNMS maintenance status for '.count($eval['unknownTargets']).' switch(es); execution blocked until maintenance state can be verified.',
                ], 503);
            }
            $compat = TemplatePolicyService::checkCompatibility($policy, $eval['eligible']);
            if (! $compat['compatible']) {
                $msg = $compat['exceedsMaxParallel']
                    ? 'Selected targets ('.count($eval['eligible']).") exceed template max_parallel_hosts limit ({$compat['maxParallelHosts']})."
                    : 'Incompatible target device(s): '.implode('; ', array_map(
                        static fn (array $r): string => "{$r['hostname']} ({$r['reason']})",
                        array_slice($compat['incompatible'], 0, 5)
                    ));

                return response()->json(['ok' => false, 'error' => $msg, 'compatibility' => $compat], 422);
            }
            $targets = array_values(array_unique(array_map(static fn (array $c): string => $c['target'], $eval['eligible'])));
            if ($targets === []) {
                return response()->json(['ok' => false, 'error' => 'All selected switches were excluded because they are currently in a LibreNMS maintenance window.'], 422);
            }
            if ($eval['blockedByRequire']) {
                return response()->json([
                    'ok' => false,
                    'error' => 'LibreNMS Scheduled Maintenance required: '.count($eval['uncoveredIds']).' selected switch(es) are outside an active maintenance window. Select a Maintenance mode duration (15m–2h) first.',
                ], 422);
            }
            if ($requiresConfirm && ! $dryRunBypass && strcasecmp($confirmText, 'CONFIRM') !== 0) {
                return response()->json([
                    'ok' => false,
                    'error' => "Confirmation required: type 'CONFIRM' to run '{$template['name']}' on {$this->pluralHosts(count($targets))}.",
                ], 422);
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
                null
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

            return response()->json(['ok' => true] + $data + [
                'hasBeforeSnapshot' => $runRec !== null && is_array($runRec['before_snapshot'] ?? null) && $runRec['before_snapshot'] !== [],
                'validation' => $runRec['validation_result'] ?? null,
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

        $deviceModels = [];
        $deviceId = (int) $request->input('device_id', 0);
        $groupId = (int) $request->input('group_id', 0);

        if ($deviceId > 0) {
            $dev = Device::findOrFail($deviceId);
            Gate::authorize('update', $dev);
            $deviceModels[] = $dev;
        } elseif ($groupId > 0) {
            $group = DeviceGroup::findOrFail($groupId);
            abort_unless(DeviceGroup::query()->hasAccess($user)->where('id', $group->id)->exists(), 403);
            try {
                $parsedIds = SemaphorePolicy::parseSelectedDeviceIds($request->input('selected_device_ids'), false);
            } catch (InvalidArgumentException $e) {
                return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
            }
            $selectedFilter = $parsedIds !== null ? array_fill_keys($parsedIds, true) : null;
            foreach ($group->devices()->get(['devices.device_id', 'hostname', 'ip', 'status', 'disabled', 'os', 'version']) as $dev) {
                if (! Gate::forUser($user)->allows('update', $dev)) {
                    continue;
                }
                if ($selectedFilter !== null && ! isset($selectedFilter[(int) $dev->device_id])) {
                    continue;
                }
                $deviceModels[] = $dev;
            }
        } else {
            try {
                $ids = SemaphorePolicy::parseSelectedDeviceIds($request->input('selected_device_ids'), true) ?? [];
            } catch (InvalidArgumentException $e) {
                return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
            }
            foreach (Device::query()->hasAccess($user)->whereIn('device_id', $ids)->get(['device_id', 'hostname', 'ip', 'status', 'disabled', 'os', 'version']) as $dev) {
                if (Gate::forUser($user)->allows('update', $dev)) {
                    $deviceModels[] = $dev;
                }
            }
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
            if ($runRec === null || empty($runRec['before_snapshot']) || ! is_array($runRec['before_snapshot'])) {
                return response()->json([
                    'ok' => false,
                    'error' => 'No pre-execution LibreNMS snapshot was recorded for this task (only tasks triggered from LibreNMS v0.16.0+ have before/after snapshots).',
                ], 422);
            }

            $deviceIds = $runRec['device_ids'];
            $devices = Device::query()
                ->whereIn('device_id', $deviceIds)
                ->get(['device_id', 'hostname', 'ip', 'status', 'disabled', 'os', 'version']);

            $after = $snapshots->captureForDevices($devices);
            $diff = DeviceStateSnapshotService::compareSnapshots($runRec['before_snapshot'], $after);
            $runs->saveValidation((int) $runRec['id'], $after, $diff);

            return response()->json(['ok' => true, 'validation' => $diff]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Post-flight validation failed.', 502, ['action' => 'validateTask', 'task_id' => $task]);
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
        Gate::authorize('update', Device::class);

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
    ): array {
        // Capture pre-execution LibreNMS health snapshot (3.4) and optionally enforce Pre-flight blockers (3.3).
        $beforeSnapshot = [];
        try {
            $snapDevices = Device::query()
                ->whereIn('device_id', $allDeviceIds)
                ->get(['device_id', 'hostname', 'ip', 'status', 'disabled', 'os', 'version']);
            $beforeSnapshot = app(DeviceStateSnapshotService::class)->captureForDevices($snapDevices);

            if ((bool) config('semaphore.preflight_enforce', false) && ! ($dryRun && SemaphorePolicy::isDryRunBypassAllowed((int) $template['id']))) {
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
                        'maintenance_state' => $maintenance->deviceMaintenanceState($sd),
                    ];
                }
                $recent = $service->recentTasks([$template], 40, $projectId);
                $required = PreflightService::requiredChecksForTemplate((int) $template['id'], (bool) $template['requiresConfirm']);
                $pf = PreflightService::evaluate($pfTargets, $beforeSnapshot, $recent, $required, $maintMinutes, 10.0, (bool) config('semaphore.preflight_ssh', false));
                if (! $pf['ready']) {
                    return [
                        'task' => null,
                        'maintId' => null,
                        'errorResponse' => response()->json([
                            'ok' => false,
                            'error' => 'Deployment blocked by Pre-flight checks ('.$pf['blockerCount'].' blocker'.($pf['blockerCount'] === 1 ? '' : 's').') — resolve failed checks first.',
                            'preflight' => $pf,
                        ], 422),
                    ];
                }
            }
        } catch (\Throwable) {
            // Snapshot capture is best-effort unless preflight_enforce blocked above.
        }

        $maintId = null;
        if ($maintMinutes > 0 && $uncoveredIds !== []) {
            try {
                $maintId = $maintenance->scheduleForDevices($uncoveredIds, $maintMinutes, (string) $template['name'], $username);
            } catch (RuntimeException $e) {
                AuditLogger::recordMaintenanceFailure($username, (string) $template['name'], $e->getMessage(), $auditDevice);

                return [
                    'task' => null,
                    'maintId' => null,
                    'errorResponse' => ErrorSanitizer::json(
                        $e,
                        'Failed to create LibreNMS maintenance window — Semaphore execution aborted.',
                        503,
                        ['action' => 'scheduleForDevices', 'template_id' => $template['id']]
                    ),
                ];
            }
        }

        $recordId = $runs->createPending($projectId, (int) $template['id'], $userId, $username, $allDeviceIds, $maintId);
        if ($beforeSnapshot !== []) {
            $runs->saveBeforeSnapshot($recordId, $beforeSnapshot);
        }

        try {
            $task = $service->trigger(
                (int) $template['id'],
                $targets,
                $username,
                $dryRun,
                $debug,
                $note,
                $scopeLabel,
                $projectId,
                $diff,
                $tags,
                $skipTags,
                $gitBranch,
                $survey
            );
            $runs->markSubmitted($recordId, (int) ($task['id'] ?? 0));

            return ['task' => $task, 'maintId' => $maintId, 'errorResponse' => null];
        } catch (SemaphoreTransportException $e) {
            $runs->markAmbiguousTimeout($recordId);

            return [
                'task' => null,
                'maintId' => $maintId,
                'errorResponse' => ErrorSanitizer::json(
                    $e,
                    'Semaphore request timed out — submission outcome is ambiguous.'
                        .($maintId !== null ? " Maintenance window #{$maintId} was kept active because Semaphore may have accepted the job." : ''),
                    504,
                    ['action' => 'trigger', 'template_id' => $template['id'], 'maintenance_schedule_id' => $maintId],
                    ['ambiguous' => true, 'maintenance_schedule_id' => $maintId]
                ),
            ];
        } catch (InvalidArgumentException|SemaphoreHttpException $e) {
            $cleaned = $maintenance->cancelCreatedSchedule($maintId);
            $runs->markFailedTrigger($recordId, $cleaned);
            if ($cleaned && $maintId !== null) {
                AuditLogger::recordMaintenanceCleanup($username, $maintId, 'Semaphore rejected task submission');
            }
            if ($e instanceof InvalidArgumentException) {
                return [
                    'task' => null,
                    'maintId' => null,
                    'errorResponse' => response()->json(['ok' => false, 'error' => $e->getMessage()], 422),
                ];
            }

            return [
                'task' => null,
                'maintId' => null,
                'errorResponse' => ErrorSanitizer::json(
                    $e,
                    'Semaphore rejected the task submission.',
                    502,
                    ['action' => 'trigger', 'template_id' => $template['id'], 'status_code' => $e->statusCode]
                ),
            ];
        }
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
