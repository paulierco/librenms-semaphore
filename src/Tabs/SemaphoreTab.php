<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tabs;

use App\Models\Device;
use App\Models\DeviceGroup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Interfaces\UI\DeviceTab;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;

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
        $isAdmin = Gate::allows('plugin.admin');
        $canManage = $isAdmin && (bool) config('semaphore.manage_project', false);
        $canManageUsers = $canManage && (bool) config('semaphore.manage_users', false);
        $targetHost = SemaphorePolicy::deviceTarget($device);
        $deviceOs = (string) ($device->os ?? '');
        $requestedProject = $request->query('project');
        $requestedProjectId = is_scalar($requestedProject) && ctype_digit((string) $requestedProject) ? (int) $requestedProject : null;

        $projects = [];
        $activeProjectId = 0;
        $templates = [];
        $deviceTasks = [];
        $allTasks = [];
        $schedules = [];
        $views = [];
        $events = [];
        $projectInfo = ['repositories' => [], 'inventories' => [], 'environments' => [], 'keys' => [], 'integrations' => []];
        $stats = TaskService::computeStats([], []);
        $runningCount = 0;
        $warnings = [];
        $error = null;

        try {
            $service = app(TaskService::class);
            $service->clearWarnings();
            $projects = $service->projects();
            $activeProjectId = $service->resolveProjectId($requestedProjectId);
            $templates = $service->templates($activeProjectId);
            $allTasks = app(TaskAuthorizationService::class)->filterVisibleTasks(
                $request->user(),
                $activeProjectId,
                $service->recentTasks($templates, 40, $activeProjectId)
            );
            $taskIds = array_values(array_filter(array_map(static fn (array $t): int => (int) ($t['id'] ?? 0), $allTasks)));
            $runMap = app(RunRecordStore::class)->findManyByTasks($activeProjectId, $taskIds);
            $allTasks = RunRecordStore::attachValidationMeta($allTasks, $runMap);
            $deviceTasks = TaskService::tasksForDevice($device, $allTasks, $runMap);
            $schedules = $service->schedules($templates, $activeProjectId);
            $views = $service->views($activeProjectId);
            $events = $service->events(40, $activeProjectId);
            $projectInfo = $service->projectInfo($activeProjectId, false);
            $warnings = $service->warnings();
            $stats = TaskService::computeStats($deviceTasks, $schedules);
            $runningCount = $stats['running'];

            // Annotate each template with OS match + latest device/project status and float OS matches first.
            $lastByTemplate = [];
            foreach ($deviceTasks as $t) {
                $tid = (int) ($t['template_id'] ?? 0);
                if ($tid > 0 && ! isset($lastByTemplate[$tid])) {
                    $lastByTemplate[$tid] = $t['status'];
                }
            }
            $compatDevice = [[
                'device_id' => (int) $device->device_id,
                'hostname' => (string) $device->hostname,
                'os' => $deviceOs,
                'hardware' => (string) ($device->hardware ?? ''),
            ]];
            $explicitPolicies = app(TemplatePolicyStore::class)->forProject($activeProjectId);
            foreach ($templates as $idx => $tpl) {
                $pol = TemplatePolicyService::resolveEffectivePolicy((int) $tpl['id'], (string) $tpl['name'], $explicitPolicies[$tpl['id']] ?? null);
                $compat = TemplatePolicyService::checkCompatibility($pol, $compatDevice);
                $templates[$idx]['policy'] = $pol;
                $templates[$idx]['riskLevel'] = $pol['risk_level'];
                $templates[$idx]['riskLabel'] = $pol['risk_label'];
                $templates[$idx]['requiresConfirm'] = ! empty($pol['requires_confirm']);
                $templates[$idx]['safeDryRun'] = ! empty($pol['safe_dry_run']);
                $templates[$idx]['compatible'] = (bool) $compat['compatible'];
                $templates[$idx]['compatibilityReasons'] = array_values(array_map(
                    static fn (array $row): string => (string) ($row['reason'] ?? ''),
                    $compat['incompatible']
                ));
                $templates[$idx]['matchesOs'] = SemaphorePolicy::templateMatchesOs($tpl, $deviceOs);
                $templates[$idx]['deviceLastStatus'] = $lastByTemplate[$tpl['id']] ?? $tpl['lastStatus'];
            }
            usort($templates, static function (array $a, array $b): int {
                return ((int) !empty($b['matchesOs']) <=> (int) !empty($a['matchesOs']))
                    ?: strcasecmp((string) $a['name'], (string) $b['name']);
            });
        } catch (\Throwable $e) {
            $error = ErrorSanitizer::capture($e, 'Unable to reach Semaphore API.', ['view' => 'SemaphoreTab'])['message'];
        }

        return [
            'canRun' => $canRun,
            'canManage' => $canManage,
            'canManageUsers' => $canManageUsers,
            'inMaintenance' => app(MaintenanceService::class)->isDeviceInMaintenance($device),
            'defaultMaintMinutes' => SemaphorePolicy::validateMaintenanceMinutes(config('semaphore.auto_maintenance_minutes', 0)),
            'requireMaintenance' => (bool) config('semaphore.require_maintenance', false),
            'syncGroups' => $this->syncGroups($request, $canRun),
            'targetHost' => $targetHost,
            'deviceOs' => $deviceOs,
            'projects' => $projects,
            'activeProjectId' => $activeProjectId,
            'templates' => $templates,
            'deviceTasks' => $deviceTasks,
            'allTasks' => $allTasks,
            'schedules' => $schedules,
            'views' => $views,
            'events' => $events,
            'projectInfo' => $projectInfo,
            'stats' => $stats,
            'runningCount' => $runningCount,
            'warnings' => $warnings,
            'error' => $error,
            'apiReachable' => $error === null,
        ];
    }

    /** @return list<array{id:int,name:string,count:int}> */
    private function syncGroups(Request $request, bool $canRun): array
    {
        if (! $canRun || ! (bool) config('semaphore.manage_project', true)) {
            return [];
        }
        try {
            $out = [];
            $rows = DeviceGroup::query()->hasAccess($request->user())->withCount('devices')->orderBy('name')->get(['id', 'name']);
            foreach ($rows as $g) {
                $out[] = ['id' => (int) $g->id, 'name' => (string) $g->name, 'count' => (int) ($g->devices_count ?? 0)];
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }
}
