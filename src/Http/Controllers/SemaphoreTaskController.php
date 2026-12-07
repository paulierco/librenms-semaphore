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
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

final class SemaphoreTaskController
{
    public function runDevice(Device $device, Request $request, TaskService $service, MaintenanceService $maintenance): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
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
        $maintMinutes = $dryRun ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));

        $target = SemaphorePolicy::deviceTarget($device);
        if ($target === null) {
            return response()->json(['ok' => false, 'error' => 'Device does not have a valid Ansible target hostname or IP.'], 422);
        }

        try {
            $resolvedProject = $service->resolveProjectId($projectId);
            $template = $this->findTemplate($service, $templateId, $resolvedProject);
            if ($template['requiresConfirm'] && ! $dryRun && strcasecmp($confirmText, (string) $device->hostname) !== 0) {
                return response()->json([
                    'ok' => false,
                    'error' => "Confirmation required: type '{$device->hostname}' to run '{$template['name']}'.",
                ], 422);
            }

            $inMaint = $maintenance->isDeviceInMaintenance($device);
            $eval = MaintenanceService::evaluateTargets(
                [['device_id' => (int) $device->device_id, 'target' => $target, 'in_maintenance' => $inMaint]],
                false,
                (bool) config('semaphore.require_maintenance', false),
                $maintMinutes,
                (bool) $template['requiresConfirm'],
                $dryRun
            );
            if ($eval['blockedByRequire']) {
                return response()->json([
                    'ok' => false,
                    'error' => "LibreNMS Scheduled Maintenance required: '{$device->hostname}' is not in an active maintenance window. Select a Maintenance mode duration (15m–2h) or schedule maintenance in LibreNMS first.",
                ], 422);
            }

            $username = (string) ($request->user()?->username ?: 'user');
            $maintId = ($maintMinutes > 0 && $eval['uncoveredIds'] !== [])
                ? $maintenance->scheduleForDevices($eval['uncoveredIds'], $maintMinutes, $template['name'], $username)
                : null;

            $task = $service->trigger(
                $templateId,
                [$target],
                $username,
                $dryRun,
                $debug,
                $note,
                "device {$device->hostname}",
                $resolvedProject,
                $diff,
                $tags,
                $skipTags,
                $gitBranch,
                $survey
            );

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
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function runGroup(DeviceGroup $group, Request $request, TaskService $service, MaintenanceService $maintenance): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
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
        $maintMinutes = $dryRun ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));

        $selectedIdsRaw = $request->input('selected_device_ids');
        $selectedFilter = null;
        if (is_array($selectedIdsRaw)) {
            $selectedFilter = [];
            foreach ($selectedIdsRaw as $rawId) {
                if (is_scalar($rawId) && ctype_digit((string) $rawId) && (int) $rawId > 0) {
                    $selectedFilter[(int) $rawId] = true;
                }
            }
        }

        $excludeInMaint = $request->has('exclude_in_maintenance')
            ? (bool) $request->boolean('exclude_in_maintenance', false)
            : (bool) config('semaphore.exclude_in_maintenance', false);

        $candidates = [];
        $devices = $group->devices()->get(['devices.device_id', 'hostname', 'ip']);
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
                    'target' => $target,
                    'in_maintenance' => $maintenance->isDeviceInMaintenance($dev),
                ];
            }
        }
        if ($candidates === []) {
            return response()->json(['ok' => false, 'error' => 'No authorized target devices selected in this LibreNMS group.'], 422);
        }

        try {
            $resolvedProject = $service->resolveProjectId($projectId);
            $template = $this->findTemplate($service, $templateId, $resolvedProject);
            $eval = MaintenanceService::evaluateTargets(
                $candidates,
                $excludeInMaint,
                (bool) config('semaphore.require_maintenance', false),
                $maintMinutes,
                (bool) $template['requiresConfirm'],
                $dryRun
            );
            $targets = array_values(array_unique(array_map(static fn (array $c): string => $c['target'], $eval['eligible'])));
            if ($targets === []) {
                return response()->json(['ok' => false, 'error' => 'All selected switches were excluded because they are currently in a LibreNMS maintenance window.'], 422);
            }
            if ($eval['blockedByRequire']) {
                return response()->json([
                    'ok' => false,
                    'error' => 'LibreNMS Scheduled Maintenance required: '.count($eval['uncoveredIds']).' selected switch(es) are outside an active maintenance window. Select a Maintenance mode duration (15m–2h) or enable Dry run.',
                ], 422);
            }
            if ($template['requiresConfirm'] && ! $dryRun && strcasecmp($confirmText, (string) $group->name) !== 0) {
                return response()->json([
                    'ok' => false,
                    'error' => "Confirmation required: type '{$group->name}' to run '{$template['name']}' on this group.",
                ], 422);
            }

            $username = (string) ($user?->username ?: 'user');
            $maintId = ($maintMinutes > 0 && $eval['uncoveredIds'] !== [])
                ? $maintenance->scheduleForDevices($eval['uncoveredIds'], $maintMinutes, $template['name'], $username)
                : null;

            $scopeSuffix = $selectedFilter !== null ? " ({$this->pluralHosts(count($targets))} selected)" : '';
            $task = $service->trigger(
                $templateId,
                $targets,
                $username,
                $dryRun,
                $debug,
                $note,
                "group {$group->name}{$scopeSuffix}",
                $resolvedProject,
                $diff,
                $tags,
                $skipTags,
                $gitBranch,
                $survey
            );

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
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function runAdhoc(Request $request, TaskService $service, MaintenanceService $maintenance): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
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
        $maintMinutes = $dryRun ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));

        $selectedIdsRaw = $request->input('selected_device_ids');
        $ids = [];
        if (is_array($selectedIdsRaw)) {
            foreach ($selectedIdsRaw as $rawId) {
                if (is_scalar($rawId) && ctype_digit((string) $rawId) && (int) $rawId > 0) {
                    $ids[(int) $rawId] = true;
                }
            }
        }
        $ids = array_keys($ids);
        if ($ids === []) {
            return response()->json(['ok' => false, 'error' => 'Select at least one target switch for an ad-hoc run.'], 422);
        }

        $excludeInMaint = $request->has('exclude_in_maintenance')
            ? (bool) $request->boolean('exclude_in_maintenance', false)
            : (bool) config('semaphore.exclude_in_maintenance', false);

        $candidates = [];
        $devices = Device::query()->hasAccess($user)->whereIn('device_id', $ids)->get(['device_id', 'hostname', 'ip']);
        foreach ($devices as $dev) {
            if (! Gate::forUser($user)->allows('update', $dev)) {
                continue;
            }
            $target = SemaphorePolicy::deviceTarget($dev);
            if ($target !== null) {
                $candidates[] = [
                    'device_id' => (int) $dev->device_id,
                    'target' => $target,
                    'in_maintenance' => $maintenance->isDeviceInMaintenance($dev),
                ];
            }
        }
        if ($candidates === []) {
            return response()->json(['ok' => false, 'error' => 'No authorized target devices selected.'], 422);
        }

        try {
            $resolvedProject = $service->resolveProjectId($projectId);
            $template = $this->findTemplate($service, $templateId, $resolvedProject);
            $eval = MaintenanceService::evaluateTargets(
                $candidates,
                $excludeInMaint,
                (bool) config('semaphore.require_maintenance', false),
                $maintMinutes,
                (bool) $template['requiresConfirm'],
                $dryRun
            );
            $targets = array_values(array_unique(array_map(static fn (array $c): string => $c['target'], $eval['eligible'])));
            if ($targets === []) {
                return response()->json(['ok' => false, 'error' => 'All selected switches were excluded because they are currently in a LibreNMS maintenance window.'], 422);
            }
            if ($eval['blockedByRequire']) {
                return response()->json([
                    'ok' => false,
                    'error' => 'LibreNMS Scheduled Maintenance required: '.count($eval['uncoveredIds']).' selected switch(es) are outside an active maintenance window. Select a Maintenance mode duration (15m–2h) or enable Dry run.',
                ], 422);
            }
            if ($template['requiresConfirm'] && ! $dryRun && strcasecmp($confirmText, 'CONFIRM') !== 0) {
                return response()->json([
                    'ok' => false,
                    'error' => "Confirmation required: type 'CONFIRM' to run '{$template['name']}' on {$this->pluralHosts(count($targets))}.",
                ], 422);
            }

            $username = (string) ($user?->username ?: 'user');
            $maintId = ($maintMinutes > 0 && $eval['uncoveredIds'] !== [])
                ? $maintenance->scheduleForDevices($eval['uncoveredIds'], $maintMinutes, $template['name'], $username)
                : null;

            $task = $service->trigger(
                $templateId,
                $targets,
                $username,
                $dryRun,
                $debug,
                $note,
                "ad-hoc ({$this->pluralHosts(count($targets))})",
                $resolvedProject,
                $diff,
                $tags,
                $skipTags,
                $gitBranch,
                $survey
            );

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
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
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

    public function endMaintenance(int $schedule, Request $request, MaintenanceService $maintenance): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        $ended = $maintenance->endScheduleNow($schedule);
        if ($ended) {
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordResourceChange($username, 'ended early', 'maintenance_window', $schedule);
        }

        return response()->json([
            'ok' => $ended,
            'message' => $ended
                ? "LibreNMS maintenance window #{$schedule} ended — alerting resumed."
                : 'Maintenance window could not be ended (only Semaphore-created windows can be ended here).',
        ], $ended ? 200 : 422);
    }

    public function history(Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $device = null;
        $rawDevice = $request->query('device');
        if (is_scalar($rawDevice) && ctype_digit((string) $rawDevice) && (int) $rawDevice > 0) {
            $device = Device::findOrFail((int) $rawDevice);
            Gate::authorize('view', $device);
        }

        try {
            $projectId = $service->resolveProjectId($this->requestedProject($request));
            $templates = $service->templates($projectId);
            $allTasks = $service->recentTasks($templates, 40, $projectId);
            $deviceTasks = $device !== null ? TaskService::tasksForDevice($device, $allTasks) : $allTasks;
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
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function show(int $task, Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            return response()->json(['ok' => true] + $service->taskWithOutput($task, $this->requestedProject($request)));
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function download(int $task, Request $request, TaskService $service): Response
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $data = $service->taskWithOutput($task, $this->requestedProject($request));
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

    public function stop(int $task, Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $service->stopTask($task, $this->requestedProject($request));
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordStop($username, $task);

            return response()->json(['ok' => true]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function destroyTask(int $task, Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $service->deleteTask($task, $this->requestedProject($request));
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordResourceChange($username, 'deleted', 'task', $task);

            return response()->json(['ok' => true, 'task_id' => $task]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function stopTemplateTasks(int $template, Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $service->stopTemplateTasks($template, $this->requestedProject($request));
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordResourceChange($username, 'stopped all running tasks for', 'template', $template);

            return response()->json(['ok' => true, 'template_id' => $template]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function storeSchedule(Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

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
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function toggleSchedule(int $schedule, Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        $active = (bool) $request->boolean('active', false);
        try {
            $service->setScheduleActive($schedule, $active, $this->requestedProject($request));
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordScheduleToggle($username, $schedule, $active);

            return response()->json(['ok' => true, 'active' => $active]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function destroySchedule(int $schedule, Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $service->deleteSchedule($schedule, $this->requestedProject($request));
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordScheduleDelete($username, $schedule);

            return response()->json(['ok' => true]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function templateTasks(int $template, Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $tasks = $service->templateTasks($template, 15, $this->requestedProject($request));

            return response()->json(['ok' => true, 'tasks' => $tasks]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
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
