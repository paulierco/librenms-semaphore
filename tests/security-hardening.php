<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Exceptions/SemaphoreHttpException.php';
require_once __DIR__.'/../src/Exceptions/SemaphoreTransportException.php';
require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/MaintenanceService.php';
require_once __DIR__.'/../src/Services/RunRecordStore.php';
require_once __DIR__.'/../src/Services/TaskAuthorizationService.php';

use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;

function assertSec(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 2.1 Maintenance creation MUST fail closed (throw RuntimeException instead of returning null when AlertSchedule is unavailable).
$maint = new MaintenanceService();
try {
    $maint->scheduleForDevices([10], 30, 'Upgrade Switch OS', 'alice');
    assertSec(false, '2.1 scheduleForDevices must fail closed (throw) when AlertSchedule cannot be created');
} catch (RuntimeException) {
    assertSec(true, '2.1 scheduleForDevices fails closed by throwing RuntimeException');
}

// 2.2 Structural verification: controller differentiates definitive HTTP rejection (cleanup) vs ambiguous timeout (preserve).
$ctrlSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreTaskController.php');
assertSec(str_contains($ctrlSrc, 'catch (SemaphoreTransportException')
    && str_contains($ctrlSrc, 'markAmbiguousTimeout')
    && str_contains($ctrlSrc, 'catch (InvalidArgumentException|SemaphoreHttpException')
    && str_contains($ctrlSrc, 'cancelCreatedSchedule($maintId)'),
    '2.2 SemaphoreTaskController rolls back maintenance on definitive rejection and preserves on ambiguous timeout');

// 2.3 Structural verification: history/show/download/templateTasks enforce per-task authorization.
assertSec(str_contains($ctrlSrc, '$taskAuth->filterVisibleTasks($user, $projectId')
    && str_contains($ctrlSrc, '$taskAuth->canViewTask($request->user(), $data[\'task\'])')
    && str_contains($ctrlSrc, 'abort_unless($taskAuth->canViewTask($request->user(), $data[\'task\']), 403)'),
    '2.3 history(), show(), download(), and templateTasks() enforce per-task authorization');

// 2.4 Task manage authorization (owner vs team vs global admin) + stopTemplateTasks restricted to plugin.admin.
$record = ['user_id' => 10, 'device_ids' => [1, 2]];
$allowAll = static fn (int $id): bool => true;
$allowOnlyOne = static fn (int $id): bool => $id === 1;

assertSec(TaskAuthorizationService::evaluateTaskManage(false, 10, $record, false, $allowAll) === true,
    '2.4 owner with update on all target devices may stop/delete own task');
assertSec(TaskAuthorizationService::evaluateTaskManage(false, 10, $record, false, $allowOnlyOne) === false,
    '2.4 owner who lost update access to one target device is denied');
assertSec(TaskAuthorizationService::evaluateTaskManage(false, 20, $record, false, $allowAll) === false,
    '2.4 another engineer is denied stopping/deleting task when allow_team_task_control=false');
assertSec(TaskAuthorizationService::evaluateTaskManage(false, 20, $record, true, $allowAll) === true,
    '2.4 teammate with update on all target devices is allowed when allow_team_task_control=true');
assertSec(TaskAuthorizationService::evaluateTaskManage(false, 20, $record, true, $allowOnlyOne) === false,
    '2.4 teammate missing update on one target device is denied even when allow_team_task_control=true');
assertSec(TaskAuthorizationService::evaluateTaskManage(true, 99, $record, false, static fn (int $id): bool => false) === true,
    '2.4 global admin may stop/delete any task');
assertSec(str_contains($ctrlSrc, "public function stopTemplateTasks") && str_contains($ctrlSrc, "Gate::authorize('plugin.admin')"),
    '2.4 stopTemplateTasks() is restricted to LibreNMS global admins (plugin.admin)');

// 2.5 Ending another engineer's maintenance window requires RunRecord + ownership/team + full schedule device scope.
assertSec(TaskAuthorizationService::evaluateMaintenanceEnd(false, 10, null, [1, 2], true, $allowAll) === false,
    '2.5 maintenance schedule without persistent RunRecord is always denied');
assertSec(TaskAuthorizationService::evaluateMaintenanceEnd(false, 20, $record, [1, 2], false, $allowAll) === false,
    '2.5 another engineer cannot end owner maintenance window when team control is disabled');
assertSec(TaskAuthorizationService::evaluateMaintenanceEnd(false, 10, $record, [1, 2, 3], false, static fn (int $id): bool => $id <= 2) === false,
    '2.5 owner cannot end maintenance window if schedule covers an unauthorized extra device');
assertSec(TaskAuthorizationService::evaluateMaintenanceEnd(false, 10, $record, [1, 2], false, $allowAll) === true,
    '2.5 owner with update on all schedule devices may end own maintenance window');
assertSec(TaskAuthorizationService::evaluateMaintenanceEnd(true, 99, $record, [1, 2, 3], false, static fn (int $id): bool => false) === true,
    '2.5 global admin may end any plugin-recorded maintenance window');

echo "All v0.12.0 security hardening tests passed.\n";
