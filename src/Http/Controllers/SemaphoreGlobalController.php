<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceGroup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AutomationRbacService;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\DeviceLockService;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\FirmwareComplianceService;
use LibreNMS\Plugins\Semaphore\Services\FirmwarePolicyStore;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\RolloutStore;
use LibreNMS\Plugins\Semaphore\Services\RunPresetStore;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;

final class SemaphoreGlobalController
{
    public function __invoke(Request $request, TaskService $service, MaintenanceService $maintenance, TaskAuthorizationService $taskAuth): mixed
    {
        abort_unless(
            SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(),
            404
        );
        Gate::authorize('viewAny', Device::class);

        $user = $request->user();
        $canRun = Gate::allows('update', Device::class);
        $isAdmin = Gate::allows('plugin.admin');
        $canManage = $isAdmin && (bool) config('semaphore.manage_project', false);
        $canManageUsers = $canManage && (bool) config('semaphore.manage_users', false);
        $requestedProject = $request->query('project');
        $requestedProjectId = is_scalar($requestedProject) && ctype_digit((string) $requestedProject) ? (int) $requestedProject : null;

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
                    'inMaintenance' => $maintenance->isDeviceInMaintenance($dev),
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

        $adhocDevices = [];
        $osSet = [];
        $locSet = [];
        if ($canRun) {
            $rawDevices = Device::query()
                ->hasAccess($user)
                ->with(['location' => static fn ($q) => $q->select(['id', 'location'])])
                ->orderBy('hostname')
                ->limit(500)
                ->get(['device_id', 'hostname', 'display', 'os', 'hardware', 'ip', 'location_id', 'version', 'uptime', 'status', 'last_polled']);
            foreach ($rawDevices as $dev) {
                if (! Gate::forUser($user)->allows('update', $dev)) {
                    continue;
                }
                $target = SemaphorePolicy::deviceTarget($dev);
                if ($target === null) {
                    continue;
                }
                $osName = (string) ($dev->os ?: 'unknown');
                $locName = trim((string) ($dev->location->location ?? ''));
                $osSet[$osName] = true;
                if ($locName !== '') {
                    $locSet[$locName] = true;
                }
                $status = (int) ($dev->status ?? 0);
                $adhocDevices[] = [
                    'device_id' => (int) $dev->device_id,
                    'hostname' => (string) $dev->hostname,
                    'display' => (string) ($dev->display ?: $dev->hostname),
                    'device_url' => route('device.overview', ['device' => (int) $dev->device_id]),
                    'os' => $osName,
                    'hardware' => trim((string) ($dev->hardware ?? '')),
                    'version' => trim((string) ($dev->version ?? '')),
                    'uptime' => $status === 1 ? $dev->formatDownUptime(true) : 'Down',
                    'uptime_seconds' => $status === 1 ? (int) ($dev->uptime ?? 0) : -1,
                    'status' => $status,
                    'location' => $locName,
                    'target' => $target,
                    'inMaintenance' => $maintenance->isDeviceInMaintenance($dev),
                ];
            }
        }
        $osList = array_keys($osSet);
        sort($osList, SORT_NATURAL | SORT_FLAG_CASE);
        $locationList = array_keys($locSet);
        sort($locationList, SORT_NATURAL | SORT_FLAG_CASE);

        $projects = [];
        $activeProjectId = 0;
        $templates = [];
        $recentTasks = [];
        $schedules = [];
        $views = [];
        $events = [];
        $projectInfo = ['repositories' => [], 'inventories' => [], 'environments' => [], 'keys' => [], 'integrations' => [], 'runners' => [], 'system' => ['version' => '', 'ansible' => '']];
        $stats = TaskService::computeStats([], []);
        $runningCount = 0;
        $warnings = [];
        $error = null;
        try {
            $service->clearWarnings();
            $projects = $service->projects();
            $activeProjectId = $service->resolveProjectId($requestedProjectId);
            $templates = $service->templates($activeProjectId);
            $explicitPolicies = app(TemplatePolicyStore::class)->forProject($activeProjectId);
            foreach ($templates as $idx => $tpl) {
                $pol = TemplatePolicyService::resolveEffectivePolicy((int) $tpl['id'], (string) $tpl['name'], $explicitPolicies[$tpl['id']] ?? null);
                $templates[$idx]['policy'] = $pol;
                $templates[$idx]['riskLevel'] = $pol['risk_level'];
                $templates[$idx]['riskLabel'] = $pol['risk_label'];
                $templates[$idx]['requiresConfirm'] = ! empty($pol['requires_confirm']);
                $templates[$idx]['safeDryRun'] = ! empty($pol['safe_dry_run']);
            }
            $recentTasks = $taskAuth->filterVisibleTasks(
                $user,
                $activeProjectId,
                $service->recentTasks($templates, 40, $activeProjectId)
            );
            $recentTaskIds = array_values(array_filter(array_map(static fn (array $t): int => (int) ($t['id'] ?? 0), $recentTasks)));
            $recentRunMap = app(RunRecordStore::class)->findManyByTasks($activeProjectId, $recentTaskIds);
            $recentTasks = RunRecordStore::attachValidationMeta($recentTasks, $recentRunMap);
            $schedules = $service->schedules($templates, $activeProjectId);
            $views = $service->views($activeProjectId);
            $events = $service->events(40, $activeProjectId);
            $projectInfo = $service->projectInfo($activeProjectId, $canManageUsers);
            $warnings = $service->warnings();
            $stats = TaskService::computeStats($recentTasks, $schedules);
            $runningCount = $stats['running'];
        } catch (\Throwable $e) {
            $error = ErrorSanitizer::capture($e, 'Unable to reach Semaphore API.', ['view' => 'SemaphoreGlobalController'])['message'];
        }

        // Attach the latest recorded task for each ad-hoc switch.
        $latestRuns = app(RunRecordStore::class)->latestForDevices($activeProjectId);
        $recentByTaskId = [];
        foreach ($recentTasks as $rt) {
            if (is_array($rt) && isset($rt['id'])) {
                $recentByTaskId[(int) $rt['id']] = $rt;
            }
        }
        $templateNames = [];
        foreach ($templates as $tpl) {
            if (is_array($tpl) && isset($tpl['id'])) {
                $templateNames[(int) $tpl['id']] = (string) ($tpl['name'] ?? ('Template #'.(int) $tpl['id']));
            }
        }
        foreach ($adhocDevices as &$adhocDev) {
            $run = $latestRuns[(int) $adhocDev['device_id']] ?? null;
            if ($run === null) {
                $adhocDev['last_job'] = null;
                continue;
            }
            $taskId = (int) $run['task_id'];
            $rt = $recentByTaskId[$taskId] ?? null;
            $created = (string) ($rt['created'] ?? '');
            if ($created === '' && $run['created_at'] !== '') {
                try {
                    $created = \Illuminate\Support\Carbon::parse($run['created_at'])->utc()->toIso8601String();
                } catch (\Throwable) {
                    $created = $run['created_at'];
                }
            }
            $adhocDev['last_job'] = [
                'task_id' => $taskId,
                'template_name' => (string) ($rt['template_name'] ?? ($templateNames[(int) $run['template_id']] ?? ('Template #'.(int) $run['template_id']))),
                'status' => (string) ($rt['status'] ?? ($run['status'] !== '' ? $run['status'] : '')),
                'created' => $created,
                'url' => (string) ($rt['url'] ?? ''),
            ];
        }
        unset($adhocDev);

        $userId = (int) ($user->user_id ?? 0);
        $rbacRole = app(AutomationRbacService::class)->findForUser($userId);
        $canApprove = Gate::allows('plugin.admin') || (
            $rbacRole !== null
            && AutomationRbacService::evaluate($rbacRole['role'], 'approve_changes')['decision'] === 'allow'
        );

        $rawApprovals = app(ChangeApprovalService::class)->recent($activeProjectId > 0 ? $activeProjectId : null, 30);
        $tplPolicyById = [];
        foreach ($templates as $tpl) {
            if (is_array($tpl) && isset($tpl['id'])) {
                $tplPolicyById[(int) $tpl['id']] = is_array($tpl['policy'] ?? null) ? $tpl['policy'] : [];
            }
        }
        foreach ($rawApprovals as &$apRow) {
            $apTid = (int) ($apRow['template_id'] ?? 0);
            $apPol = $tplPolicyById[$apTid] ?? TemplatePolicyService::resolveEffectivePolicy($apTid, (string) ($apRow['template_name'] ?? ''), null);
            $apPrepared = is_array($apRow['payload']['prepared_params'] ?? null) ? $apRow['payload']['prepared_params'] : [];
            $apDry = ! empty($apPrepared['dry_run']);
            $apDryBypass = $apDry && ! empty($apPol['safe_dry_run']) && SemaphorePolicy::isDryRunBypassAllowed($apTid);
            $apHosts = is_array($apRow['payload']['target_hostnames'] ?? null) ? array_values($apRow['payload']['target_hostnames']) : [];
            $apRow['requires_confirm'] = ! empty($apPol['requires_confirm']) && ! $apDryBypass;
            $apRow['confirm_expected'] = count($apHosts) === 1 ? (string) $apHosts[0] : 'CONFIRM';
        }
        unset($apRow);

        return response()->view('semaphore::global.index', [
            'canRun' => $canRun,
            'canManage' => $canManage,
            'canManageUsers' => $canManageUsers,
            'defaultMaintMinutes' => SemaphorePolicy::validateMaintenanceMinutes(config('semaphore.auto_maintenance_minutes', 0)),
            'requireMaintenance' => (bool) config('semaphore.require_maintenance', false),
            'defaultExcludeInMaintenance' => (bool) config('semaphore.exclude_in_maintenance', false),
            'syncGroups' => array_map(static fn (array $g): array => ['id' => $g['id'], 'name' => $g['name'], 'count' => count($g['members'])], $groups),
            'projects' => $projects,
            'activeProjectId' => $activeProjectId,
            'groups' => $groups,
            'adhocDevices' => $adhocDevices,
            'osList' => $osList,
            'locationList' => $locationList,
            'templates' => $templates,
            'recentTasks' => $recentTasks,
            'schedules' => $schedules,
            'views' => $views,
            'events' => $events,
            'projectInfo' => $projectInfo,
            'stats' => $stats,
            'runningCount' => $runningCount,
            'rollouts' => app(RolloutStore::class)->recentForProject($activeProjectId > 0 ? $activeProjectId : null, 20),
            'approvals' => $rawApprovals,
            'firmwarePolicies' => ($fwPols = app(FirmwarePolicyStore::class)->all()),
            'firmwareReport' => FirmwareComplianceService::evaluateFleet(
                SemaphoreFirmwareController::loadAccessibleDevices($user),
                $fwPols
            ),
            'canApprove' => $canApprove,
            'waitingApprovalsCount' => $canApprove
                ? app(ChangeApprovalService::class)->waitingCountForApprover(
                    $userId,
                    $activeProjectId > 0 ? $activeProjectId : null,
                    Gate::allows('plugin.admin'),
                    $rbacRole,
                )
                : 0,
            'currentUserId' => $userId,
            'presets' => app(RunPresetStore::class)->listVisible($userId, $activeProjectId > 0 ? $activeProjectId : null, null, 12),
            'warnings' => $warnings,
            'lockHealth' => app(DeviceLockService::class)->health(),
            'error' => $error,
            'apiReachable' => $error === null,
            'maxGroupHosts' => max(1, min(200, (int) config('semaphore.max_group_hosts', 50))),
            'inventoryEnabled' => (bool) config('semaphore.inventory_enabled', false),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }
}
