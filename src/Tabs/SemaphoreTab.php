<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tabs;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Interfaces\UI\DeviceTab;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

final class SemaphoreTab implements DeviceTab
{
    public function visible(Device $device): bool
    {
        return SemaphoreServiceProvider::isEnabled()
            && config('semaphore.device_tab', true)
            && SemaphoreServiceProvider::isConfigured()
            && Gate::allows('view', $device);
    }

    public function slug(): string { return 'semaphore'; }
    public function icon(): string { return 'fa-cogs'; }
    public function name(): string { return 'Automation'; }

    /** @return array<string,mixed> */
    public function data(Device $device, Request $request): array
    {
        Gate::authorize('view', $device);
        abort_unless($this->visible($device), 404);

        $canRun = Gate::allows('update', $device);
        $targetHost = SemaphorePolicy::deviceTarget($device);
        $templates = [];
        $deviceTasks = [];
        $allTasks = [];
        $error = null;

        try {
            $service = app(TaskService::class);
            $templates = $service->templates();
            $allTasks = $service->recentTasks($templates, 40);
            $deviceTasks = TaskService::tasksForDevice($device, $allTasks);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        return [
            'canRun' => $canRun,
            'targetHost' => $targetHost,
            'templates' => $templates,
            'deviceTasks' => $deviceTasks,
            'allTasks' => $allTasks,
            'error' => $error,
            'apiReachable' => $error === null,
        ];
    }
}
