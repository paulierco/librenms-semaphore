<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/AutomationRbacService.php';
require_once __DIR__.'/../src/Services/ChangeApprovalService.php';

use LibreNMS\Plugins\Semaphore\Services\AutomationRbacService;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;

function config(string $key, mixed $default = null): mixed
{
    return $default;
}

function assertRbac(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 3.7 Granular Automation RBAC role matrix
assertRbac(AutomationRbacService::evaluate('noc', 'run_diagnostics')['decision'] === 'allow',
    '3.7 NOC can run diagnostics');
assertRbac(AutomationRbacService::evaluate('noc', 'modify_config')['decision'] === 'deny',
    '3.7 NOC cannot modify configuration');
assertRbac(AutomationRbacService::evaluate('engineer', 'upgrade_firmware')['decision'] === 'approval',
    '3.7 Engineer requires approval for firmware upgrades');
assertRbac(AutomationRbacService::evaluate('senior', 'upgrade_firmware')['decision'] === 'allow'
    && AutomationRbacService::evaluate('senior', 'reboot_core')['decision'] === 'approval'
    && AutomationRbacService::evaluate('senior', 'approve_changes')['decision'] === 'allow',
    '3.7 Senior can upgrade firmware & approve changes, but needs approval to reboot core');
assertRbac(AutomationRbacService::evaluate('admin', 'manage_credentials')['decision'] === 'allow'
    && AutomationRbacService::evaluate('senior', 'manage_credentials')['decision'] === 'deny',
    '3.7 Only Admin can manage credentials');

// 3.7 Scope restrictions (project, OS, site, max_risk)
$scope = [
    'allowed_projects' => [3],
    'allowed_os' => ['aos7', 'aos8'],
    'allowed_locations' => ['Plant-A'],
    'max_risk' => 'medium',
];
assertRbac(AutomationRbacService::evaluate('senior', 'modify_config', $scope, ['project_id' => 3, 'risk_level' => 'medium', 'device_os' => ['aos8'], 'device_locations' => ['Plant-A']])['decision'] === 'allow',
    '3.7 Scope restrictions allow matching project, OS, site, and risk');
assertRbac(AutomationRbacService::evaluate('senior', 'modify_config', $scope, ['project_id' => 3, 'risk_level' => 'high', 'device_os' => ['aos8'], 'device_locations' => ['Plant-A']])['decision'] === 'deny',
    '3.7 Scope restrictions block template exceeding max_risk');
assertRbac(AutomationRbacService::evaluate('senior', 'modify_config', $scope, ['project_id' => 3, 'risk_level' => 'low', 'device_os' => ['iosxe'], 'device_locations' => ['Plant-A']])['decision'] === 'deny',
    '3.7 Scope restrictions block device OS outside allowed_os');
assertRbac(AutomationRbacService::evaluate('senior', 'modify_config', $scope, ['project_id' => 3, 'risk_level' => 'low', 'device_os' => ['aos8'], 'device_locations' => ['Plant-B']])['decision'] === 'deny',
    '3.7 Scope restrictions block device outside allowed_locations');

// 3.8 Change ticket validation & separation of duties + multi-approver critical workflow
assertRbac(ChangeApprovalService::validateTicketFormat('chg0012345') === 'CHG0012345',
    '3.8 valid ServiceNow change ticket accepted and normalized');
try {
    ChangeApprovalService::validateTicketFormat('INVALID-123');
    assertRbac(false, '3.8 invalid change ticket must be rejected');
} catch (InvalidArgumentException) {
    assertRbac(true, '3.8 invalid ServiceNow change ticket rejected');
}

$critReq = [
    'status' => 'pending',
    'requester_user_id' => 10,
    'required_approvals' => 2,
    'approvals' => [],
];
try {
    ChangeApprovalService::applyApprovalVote($critReq, 10, 'alice');
    assertRbac(false, '3.8 requester must not self-approve');
} catch (InvalidArgumentException) {
    assertRbac(true, '3.8 separation of duties blocks requester self-approval');
}

$vote1 = ChangeApprovalService::applyApprovalVote($critReq, 20, 'bob');
assertRbac($vote1['status'] === 'pending' && count($vote1['approvals']) === 1,
    '3.8 critical request stays pending after 1/2 approvals');
$critReq['approvals'] = $vote1['approvals'];
$vote2 = ChangeApprovalService::applyApprovalVote($critReq, 30, 'carol');
assertRbac($vote2['status'] === 'approved' && count($vote2['approvals']) === 2,
    '3.8 critical request becomes approved after 2 distinct approvals');

// Section 8 Sensitive log redaction
$rawLog = "Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.secret123456\nansible_password=SuperSecret99\n-----BEGIN RSA PRIVATE KEY-----";
$redacted = SemaphorePolicy::redactSensitiveOutput($rawLog);
assertRbac(! str_contains($redacted, 'secret123456')
    && ! str_contains($redacted, 'SuperSecret99')
    && ! str_contains($redacted, 'BEGIN RSA PRIVATE KEY')
    && str_contains($redacted, '[REDACTED]'),
    '8.x SemaphorePolicy::redactSensitiveOutput masks bearer tokens, passwords, and private keys');

echo "All v0.19.0 RBAC, approval & security guardrail tests passed.\n";
