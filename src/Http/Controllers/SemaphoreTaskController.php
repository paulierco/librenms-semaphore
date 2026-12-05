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
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

final class SemaphoreTaskController
{
    public function runDevice(Device $device, Request $request, TaskService $service): JsonResponse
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

            $username = (string) ($request->user()?->username ?: 'user');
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

            return response()->json(['ok' => true, 'task' => $task]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function runGroup(DeviceGroup $group, Request $request, TaskService $service): JsonResponse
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

        $targets = [];
        $devices = $group->devices()->get(['devices.device_id', 'hostname', 'ip']);
        foreach ($devices as $dev) {
            if (! Gate::forUser($user)->allows('update', $dev)) {
                continue;
            }
            $target = SemaphorePolicy::deviceTarget($dev);
            if ($target !== null) {
                $targets[] = $target;
            }
        }
        $targets = array_values(array_unique($targets));
        if ($targets === []) {
            return response()->json(['ok' => false, 'error' => 'No authorized target devices found in this LibreNMS group.'], 422);
        }

        try {
            $resolvedProject = $service->resolveProjectId($projectId);
            $template = $this->findTemplate($service, $templateId, $resolvedProject);
            if ($template['requiresConfirm'] && ! $dryRun && strcasecmp($confirmText, (string) $group->name) !== 0) {
                return response()->json([
                    'ok' => false,
                    'error' => "Confirmation required: type '{$group->name}' to run '{$template['name']}' on this group.",
                ], 422);
            }

            $username = (string) ($user?->username ?: 'user');
            $task = $service->trigger(
                $templateId,
                $targets,
                $username,
                $dryRun,
                $debug,
                $note,
                "group {$group->name}",
                $resolvedProject,
                $diff,
                $tags,
                $skipTags,
                $gitBranch,
                $survey
            );

            AuditLogger::recordTrigger($username, $template['name'], (int) $task['id'], $dryRun, null, (string) $group->name, count($targets));

            return response()->json(['ok' => true, 'task' => $task, 'hostCount' => count($targets)]);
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

    private function requestedProject(Request $request): ?int
    {
        $raw = $request->input('project_id', $request->query('project'));
        if (is_scalar($raw) && ctype_digit((string) $raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return null;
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
