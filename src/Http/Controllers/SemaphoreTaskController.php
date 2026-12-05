<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        $templateId = (int) $request->input('template_id', 0);
        $dryRun = (bool) $request->boolean('dry_run', false);
        $debug = (bool) $request->boolean('debug', false);
        $note = is_string($request->input('note')) ? $request->input('note') : null;
        $confirmText = is_string($request->input('confirm_text')) ? trim($request->input('confirm_text')) : '';

        $target = SemaphorePolicy::deviceTarget($device);
        if ($target === null) {
            return response()->json(['ok' => false, 'error' => 'Device does not have a valid Ansible target hostname or IP.'], 422);
        }

        try {
            $template = $this->findTemplate($service, $templateId);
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
                "device {$device->hostname}"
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

        $templateId = (int) $request->input('template_id', 0);
        $dryRun = (bool) $request->boolean('dry_run', false);
        $debug = (bool) $request->boolean('debug', false);
        $note = is_string($request->input('note')) ? $request->input('note') : null;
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
            $template = $this->findTemplate($service, $templateId);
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
                "group {$group->name}"
            );

            AuditLogger::recordTrigger($username, $template['name'], (int) $task['id'], $dryRun, null, (string) $group->name, count($targets));

            return response()->json(['ok' => true, 'task' => $task, 'hostCount' => count($targets)]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function show(int $task, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            return response()->json(['ok' => true] + $service->taskWithOutput($task));
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    public function stop(int $task, Request $request, TaskService $service): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $service->stopTask($task);
            $username = (string) ($request->user()?->username ?: 'user');
            AuditLogger::recordStop($username, $task);

            return response()->json(['ok' => true]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }

    /** @return array{id:int,name:string,requiresConfirm:bool} */
    private function findTemplate(TaskService $service, int $templateId): array
    {
        if (! SemaphorePolicy::isTemplateAllowed($templateId)) {
            throw new InvalidArgumentException('Selected template is not allowed.');
        }
        foreach ($service->templates() as $tpl) {
            if ($tpl['id'] === $templateId) {
                return $tpl;
            }
        }
        throw new InvalidArgumentException('Selected template was not found in Semaphore.');
    }
}
