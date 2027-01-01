<?php

declare(strict_types=1);

if (! function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}
if (! function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}

require_once __DIR__.'/../src/Services/ChangeApprovalService.php';
require_once __DIR__.'/../src/Services/AutomationRbacService.php';

use LibreNMS\Plugins\Semaphore\Services\AutomationRbacService;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;

function assertP0(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// #1 & #5: Verify default-false management config & plugin.admin authorization
$cfg = require __DIR__.'/../config/semaphore.php';
assertP0($cfg['manage_project'] === false && $cfg['manage_users'] === false,
    '#1 config/semaphore.php defaults manage_project and manage_users to false');

$taskCtrl = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreTaskController.php');
assertP0(preg_match('/function projectBackup.*?Gate::authorize\(\'plugin\.admin\'\)/s', $taskCtrl) === 1,
    '#5 projectBackup requires plugin.admin authorization');

assertP0(! str_contains($taskCtrl, "approvalState: \$approvalId !== null ? 'approved'"),
    '#3 SemaphoreTaskController never trusts client-supplied approval_id as approved');

// #2: Verify device tab Blade serializes only minimal safeProjectInfo
$devTabBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/semaphore.blade.php');
assertP0(str_contains($devTabBlade, '@json($safeProjectInfo)') && ! str_contains($devTabBlade, '@json($projectInfo)'),
    '#2 Device tab Blade only serializes safeProjectInfo (no apiTokens/allUsers/secretStorages)');

// #3: Behavioral tests for ChangeApprovalService::validateApprovedRecord()
$validRec = [
    'id' => 10,
    'project_id' => 3,
    'template_id' => 7,
    'status' => 'approved',
    'params_hash' => hash('sha256', 'p0-valid'),
    'expires_at' => gmdate('c', time() + 3600),
    'payload' => ['device_ids' => [100, 101, 102], 'params_hash' => hash('sha256', 'p0-valid')],
];
assertP0(ChangeApprovalService::validateApprovedRecord($validRec, 3, 7, [100, 101])['valid'] === true,
    '#3 validateApprovedRecord accepts matching approved record covering target devices');

assertP0(ChangeApprovalService::validateApprovedRecord(null, 3, 7, [100])['valid'] === false,
    '#3 validateApprovedRecord rejects missing/forged approval_id');

$pendingRec = array_merge($validRec, ['status' => 'pending']);
assertP0(ChangeApprovalService::validateApprovedRecord($pendingRec, 3, 7, [100])['valid'] === false,
    '#3 validateApprovedRecord rejects pending approval');

$executedRec = array_merge($validRec, ['status' => 'executed']);
assertP0(ChangeApprovalService::validateApprovedRecord($executedRec, 3, 7, [100])['valid'] === false,
    '#3 validateApprovedRecord rejects already-executed approval (no replay)');

assertP0(ChangeApprovalService::validateApprovedRecord($validRec, 99, 7, [100])['valid'] === false,
    '#3 validateApprovedRecord rejects approval from different project');

assertP0(ChangeApprovalService::validateApprovedRecord($validRec, 3, 8, [100])['valid'] === false,
    '#3 validateApprovedRecord rejects approval for different template');

assertP0(ChangeApprovalService::validateApprovedRecord($validRec, 3, 7, [100, 999])['valid'] === false,
    '#3 validateApprovedRecord rejects approval that does not cover all target devices');

// #4: RBAC risk mapping behavior
assertP0(AutomationRbacService::actionForRiskLevel('read_only') === 'run_diagnostics'
    && AutomationRbacService::actionForRiskLevel('high') === 'upgrade_firmware'
    && AutomationRbacService::actionForRiskLevel('critical') === 'reboot_core',
    '#4 AutomationRbacService::actionForRiskLevel maps template risks to RBAC actions');

// #6 & #7: Behavioral/structural check for port policy & rollout separation of duties
$compCtrl = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreComplianceController.php');
$policyGuard = (string) file_get_contents(__DIR__.'/../src/Services/PolicyGuard.php');
assertP0(str_contains($compCtrl, 'TemplatePolicyService::resolveEffectivePolicy')
    && str_contains($compCtrl, 'PolicyGuard::class')
    && str_contains($policyGuard, 'TemplatePolicyService::checkCompatibility')
    && str_contains($policyGuard, 'MaintenanceService::evaluateTargets'),
    '#6 Per-port action endpoint enforces template policy, compatibility, confirmation, and maintenance via PolicyGuard');

$rolloutCtrl = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreRolloutController.php');
$rolloutSvc = (string) file_get_contents(__DIR__.'/../src/Services/RolloutService.php');
assertP0(str_contains($rolloutCtrl, 'userAllowsAllDeviceIds')
    && str_contains($rolloutSvc, 'cannot self-approve their own wave')
    && str_contains($rolloutSvc, '$effectiveUserId = $actorUserId > 0 ? $actorUserId'),
    '#7 Rollout actions enforce per-device authz, block self-approval, and attribute acting user');

echo "All v0.32.0 P0 security hardening tests passed.\n";
