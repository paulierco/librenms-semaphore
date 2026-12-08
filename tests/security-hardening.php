<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Exceptions/SemaphoreHttpException.php';
require_once __DIR__.'/../src/Exceptions/SemaphoreTransportException.php';
require_once __DIR__.'/../src/Services/SemaphoreClient.php';
require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/ErrorSanitizer.php';
require_once __DIR__.'/../src/Services/MaintenanceService.php';
require_once __DIR__.'/../src/Services/RunRecordStore.php';
require_once __DIR__.'/../src/Services/TaskAuthorizationService.php';
require_once __DIR__.'/../src/Services/TaskService.php';

use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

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
$orchSrc = (string) file_get_contents(__DIR__.'/../src/Services/ExecutionOrchestrator.php');
assertSec(str_contains($ctrlSrc, 'ExecutionOrchestrator::class')
    && str_contains($orchSrc, 'catch (SemaphoreTransportException')
    && str_contains($orchSrc, 'markAmbiguousTimeout')
    && str_contains($orchSrc, 'catch (InvalidArgumentException|SemaphoreHttpException')
    && str_contains($orchSrc, 'cancelCreatedSchedule($maintId)'),
    '2.2 ExecutionOrchestrator rolls back maintenance on definitive rejection and preserves on ambiguous timeout');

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

// 2.7 Dry run bypass only permitted for templates explicitly listed in safe_dry_run_templates.
assertSec(SemaphorePolicy::isDryRunBypassAllowed(2, '') === false,
    '2.7 dry-run bypass denied by default when safe_dry_run_templates is empty');
assertSec(SemaphorePolicy::isDryRunBypassAllowed(2, '1,2,5') === true
    && SemaphorePolicy::isDryRunBypassAllowed(3, '1,2,5') === false,
    '2.7 dry-run bypass allowed only for explicitly reviewed template IDs');

// 2.8 Three-state maintenance detection (active / inactive / unknown) + fail-closed on unknown.
$unknownDev = (object) ['device_id' => 5];
assertSec($maint->deviceMaintenanceState($unknownDev) === MaintenanceService::STATE_UNKNOWN,
    '2.8 deviceMaintenanceState returns unknown when LibreNMS method is unavailable');
$throwingDev = new class {
    public int $device_id = 6;
    public function isUnderMaintenance(): bool { throw new RuntimeException('DB offline'); }
};
assertSec($maint->deviceMaintenanceState($throwingDev) === MaintenanceService::STATE_UNKNOWN,
    '2.8 deviceMaintenanceState returns unknown when isUnderMaintenance throws');
$unknownEval = MaintenanceService::evaluateTargets(
    [['device_id' => 6, 'target' => 'sw6.lan', 'maintenance_state' => MaintenanceService::STATE_UNKNOWN]],
    false,
    false,
    0,
    true,
    false
);
assertSec($unknownEval['blockedByUnknown'] === true && $unknownEval['unknownTargets'] === ['sw6.lan'],
    '2.8 evaluateTargets blocks disruptive execution when maintenance state is unknown');

// 2.9 Malformed selected_device_ids rejected (HTTP 422) instead of widening group run.
foreach (['12', 12, true, [], ['abc'], [0], [-1], [1, 'bad']] as $badSel) {
    try {
        SemaphorePolicy::parseSelectedDeviceIds($badSel, false);
        assertSec(false, '2.9 malformed selected_device_ids must throw InvalidArgumentException');
    } catch (InvalidArgumentException) {
        assertSec(true, '2.9 rejected malformed selected_device_ids: '.json_encode($badSel));
    }
}
assertSec(SemaphorePolicy::parseSelectedDeviceIds(null, false) === null
    && SemaphorePolicy::parseSelectedDeviceIds(['1', 2, '2'], false) === [1, 2],
    '2.9 parseSelectedDeviceIds accepts valid integer arrays and deduplicates');

// 2.10 ErrorSanitizer strips internal exception messages and attaches correlation ID; controllers do not leak $e->getMessage() on 502.
$captured = ErrorSanitizer::capture(new RuntimeException('SQLSTATE[HY000] internal://10.0.0.5:3000'), 'Semaphore API request failed.');
assertSec(str_starts_with($captured['correlationId'], 'sem-')
    && str_contains($captured['message'], $captured['correlationId'])
    && ! str_contains($captured['message'], 'SQLSTATE')
    && ! str_contains($captured['message'], '10.0.0.5'),
    '2.10 ErrorSanitizer redacts internal exception details and includes correlation ID');

$mgmtSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreManageController.php');
$setSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreSettingsController.php');
assertSec(! str_contains($ctrlSrc, "'error' => \$e->getMessage()], 502")
    && ! str_contains($mgmtSrc, "'error' => \$e->getMessage()], 502")
    && ! str_contains($setSrc, "'error' => \$e->getMessage()], 502"),
    '2.10 controllers do not expose raw internal exception messages on 502 responses');

// 2.11 Invalid template allowlist MUST fail closed (never allow all templates).
assertSec(SemaphorePolicy::parseTemplateAllowlist('')['mode'] === 'unrestricted'
    && SemaphorePolicy::isTemplateAllowed(7, '') === true,
    '2.11 empty allowlist is explicitly unrestricted');
foreach (['abc', '1,abc', '1,,2', '0', '-5', ',,,'] as $badAllow) {
    assertSec(SemaphorePolicy::parseTemplateAllowlist($badAllow)['mode'] === 'invalid'
        && SemaphorePolicy::isTemplateAllowed(1, $badAllow) === false,
        "2.11 invalid allowlist '{$badAllow}' fails closed and denies execution");
}

// 2.12 Strict Ansible target validation: reject reserved identifiers, colon patterns, and loopback; canonicalize valid IPv6.
foreach (['all', 'ALL', 'ungrouped', 'localhost', '127.0.0.1', '127.0.1.1', '::1', '::', '0.0.0.0', 'web:db', 'sw1:sw2', 'all[0:5]'] as $badTarget) {
    try {
        SemaphorePolicy::validateTargetHost($badTarget);
        assertSec(false, "2.12 target '{$badTarget}' must be rejected");
    } catch (InvalidArgumentException) {
        assertSec(true, "2.12 rejected unsafe/reserved Ansible target: {$badTarget}");
    }
}
assertSec(SemaphorePolicy::validateTargetHost('2001:0db8::0001') === '2001:db8::1',
    '2.12 valid non-loopback IPv6 address is accepted and canonicalized');

// 2.13 tasksForDevice() uses exact device_id from run records and NEVER substring-matches messages.
$dev01 = (object) ['device_id' => 10, 'hostname' => 'switch-01', 'ip' => '10.0.0.1'];
$tasks = [
    ['id' => 1, 'limit' => 'switch-010', 'message' => '[LibreNMS:alice] device switch-010'],
    ['id' => 2, 'limit' => 'switch-011', 'message' => '[LibreNMS:alice] device switch-011'],
    ['id' => 3, 'limit' => '', 'message' => '[LibreNMS:alice] upgraded switch-010 and 10.0.0.10'],
    ['id' => 4, 'limit' => 'switch-01', 'message' => 'external run'],
    ['id' => 5, 'limit' => 'other-host', 'message' => 'recorded by device_id'],
];
$runMap = [
    5 => ['device_ids' => [10]],
];
$matched01 = TaskService::tasksForDevice($dev01, $tasks, $runMap);
$matchedIds = array_map(static fn (array $t): int => $t['id'], $matched01);
assertSec($matchedIds === [4, 5],
    '2.13 tasksForDevice matches exact device_id / exact limit token and never matches switch-010/011 substrings');

// 2.14 Schedule endpoints restricted to plugin.admin and disruptive schedule guard present in TaskService.
$taskSvcSrc = (string) file_get_contents(__DIR__.'/../src/Services/TaskService.php');
assertSec(str_contains($taskSvcSrc, "config('semaphore.allow_disruptive_schedules', false)")
    && str_contains($taskSvcSrc, "Disruptive templates cannot be scheduled"),
    '2.14 TaskService::createSchedule blocks disruptive unattended schedules by default');

// 2.15 Cron validation numeric bounds, 6-field preview, standard DOM/DOW OR semantics, >31-day search, and timezone.
foreach (['61 * * * *', '0 25 * * *', '0 0 32 * *', '0 0 * 13 *', '0 0 * * 8', '*/0 * * * *', '10-5 * * * *', '60 0 0 * * *'] as $badCron) {
    try {
        SemaphorePolicy::validateCron($badCron);
        assertSec(false, "2.15 invalid cron '{$badCron}' must be rejected");
    } catch (InvalidArgumentException) {
        assertSec(true, "2.15 rejected out-of-range/invalid cron: {$badCron}");
    }
}
// 6-field cron with seconds is validated and previewed
assertSec(SemaphorePolicy::validateCron('30 0 2 * * *') === '30 0 2 * * *', '2.15 6-field cron accepted');
$sixField = SemaphorePolicy::describeCron('30 0 2 * * *', strtotime('2026-12-08 01:00:00 UTC'), 'UTC');
assertSec($sixField['nextRun'] === '2026-12-08 02:00:30 UTC', '2.15 6-field cron produces nextRun with seconds');
// Standard cron OR semantics when both DOM and DOW are restricted:
// 2026-12-08 is a Tuesday (dow=2). "0 2 15 * 3" = 15th of month OR Wednesdays at 02:00.
// Next run after 2026-12-08 00:00 UTC MUST be Wednesday 2026-12-09 02:00 (not waiting for a Wednesday the 15th!).
$orDesc = SemaphorePolicy::describeCron('0 2 15 * 3', strtotime('2026-12-08 00:00:00 UTC'), 'UTC');
assertSec($orDesc['nextRun'] === '2026-12-09 02:00 UTC', '2.15 cron DOM+DOW uses standard OR semantics');
// Multi-year (>31 day) search: next Feb 29 from Dec 2026 is 2028-02-29!
$leapDesc = SemaphorePolicy::describeCron('0 0 29 2 *', strtotime('2026-12-08 00:00:00 UTC'), 'UTC');
assertSec($leapDesc['nextRun'] === '2028-02-29 00:00 UTC', '2.15 cron next-run searches beyond 31 days (finds leap day 2028-02-29)');
// Timezone-aware next-run calculation
$tzDesc = SemaphorePolicy::describeCron('0 9 * * *', strtotime('2026-12-08 08:30:00 UTC'), 'America/New_York');
assertSec($tzDesc['nextRun'] === '2026-12-08 09:00 America/New_York', '2.15 cron next-run honors configured scheduling timezone');

// 2.18 Git ref allowlist & SHA pinning (fail-closed on invalid policy).
assertSec(SemaphorePolicy::isGitRefAllowed('main', '') === true, '2.18 empty git ref policy is unrestricted');
assertSec(SemaphorePolicy::isGitRefAllowed('main', 'main,release/*,v*,sha') === true
    && SemaphorePolicy::isGitRefAllowed('release/2026.12', 'main,release/*,v*,sha') === true
    && SemaphorePolicy::isGitRefAllowed('v1.4.2', 'main,release/*,v*,sha') === true
    && SemaphorePolicy::isGitRefAllowed('a1b2c3d4e5f6', 'main,release/*,v*,sha') === true
    && SemaphorePolicy::isGitRefAllowed('feature/unapproved', 'main,release/*,v*,sha') === false,
    '2.18 git ref allowlist enforces exact branches, release/tag globs, and SHA pinning');
assertSec(SemaphorePolicy::isGitRefAllowed('main', 'main,,bad ref') === false,
    '2.18 malformed git ref policy fails closed');

echo "All v0.15.0 security hardening tests passed.\n";
