<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Hooks;

use App\Models\Device;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

final class DeviceOverview implements DeviceOverviewHook
{
    public function authorize(Device $device): bool
    {
        return SemaphoreServiceProvider::isEnabled()
            && config('semaphore.overview_panel', false)
            && SemaphoreServiceProvider::isConfigured()
            && Gate::allows('view', $device);
    }

    public function handle(string $pluginName, Device $device, TaskService $service): View
    {
        $lastTask = null;
        $runningCount = 0;
        try {
            $projectId = $service->resolveProjectId();
            $templates = $service->templates($projectId);
            $tasks = TaskService::tasksForDevice($device, $service->recentTasks($templates, 30, $projectId));
            $lastTask = $tasks[0] ?? null;
            foreach ($tasks as $t) {
                if (in_array($t['status'] ?? '', ['running', 'waiting'], true)) {
                    $runningCount++;
                }
            }
        } catch (\Throwable) {
            $lastTask = null;
        }

        return view('semaphore::hooks.device-overview', [
            'device' => $device,
            'lastTask' => $lastTask,
            'runningCount' => $runningCount,
        ]);
    }
}
