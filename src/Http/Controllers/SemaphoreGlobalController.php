<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceGroup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

final class SemaphoreGlobalController
{
    public function __invoke(Request $request, TaskService $service): mixed
    {
        abort_unless(
            SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(),
            404
        );
        Gate::authorize('viewAny', Device::class);

        $user = $request->user();
        $canRun = Gate::allows('update', Device::class);

        $groups = [];
        $rawGroups = DeviceGroup::query()
            ->hasAccess($user)
            ->orderBy('name')
            ->with(['devices' => static fn ($q) => $q->select(['devices.device_id', 'hostname', 'display', 'os', 'ip'])])
            ->get(['id', 'name', 'desc']);

        foreach ($rawGroups as $group) {
            $members = [];
            foreach ($group->devices as $dev) {
                if (! Gate::forUser($user)->allows('view', $dev)) {
                    continue;
                }
                $target = SemaphorePolicy::deviceTarget($dev);
                if ($target === null) {
                    continue;
                }
                $members[] = [
                    'device_id' => (int) $dev->device_id,
                    'hostname' => (string) $dev->hostname,
                    'display' => (string) ($dev->display ?: $dev->hostname),
                    'os' => (string) ($dev->os ?: 'unknown'),
                    'target' => $target,
                    'canUpdate' => Gate::forUser($user)->allows('update', $dev),
                ];
            }
            $groups[] = [
                'id' => (int) $group->id,
                'name' => (string) $group->name,
                'desc' => (string) ($group->desc ?? ''),
                'members' => $members,
                'ansibleGroup' => 'group_'.SemaphorePolicy::ansibleGroupSlug((string) $group->name),
            ];
        }

        $templates = [];
        $recentTasks = [];
        $error = null;
        try {
            $templates = $service->templates();
            $recentTasks = $service->recentTasks($templates, 40);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        return view('semaphore::global.index', [
            'canRun' => $canRun,
            'groups' => $groups,
            'templates' => $templates,
            'recentTasks' => $recentTasks,
            'error' => $error,
            'apiReachable' => $error === null,
            'maxGroupHosts' => max(1, min(200, (int) config('semaphore.max_group_hosts', 50))),
            'inventoryEnabled' => (bool) config('semaphore.inventory_enabled', false),
        ]);
    }
}
