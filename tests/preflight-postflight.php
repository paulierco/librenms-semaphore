<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/MaintenanceService.php';
require_once __DIR__.'/../src/Services/DeviceStateSnapshotService.php';
require_once __DIR__.'/../src/Services/PreflightService.php';

use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\PreflightService;

$GLOBALS['pf_cfg'] = [
    'semaphore.preflight_rules' => '',
    'semaphore.preflight_ssh' => false,
];

function config(string $key, mixed $default = null): mixed
{
    return $GLOBALS['pf_cfg'][$key] ?? $default;
}

function assertPf(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 3.3 Per-template pre-flight rules parsing
$rules = '2:snmp,ssh,storage,alerts,maintenance,jobs; 1:snmp,jobs';
$req2 = PreflightService::requiredChecksForTemplate(2, true, $rules);
$req1 = PreflightService::requiredChecksForTemplate(1, false, $rules);
assertPf(in_array('ssh_reachability', $req2, true) && in_array('available_storage', $req2, true) && count($req2) === 6,
    '3.3 per-template preflight rules select all 6 checks for firmware template #2');
assertPf($req1 === ['snmp_reachability', 'existing_automation_jobs'],
    '3.3 per-template preflight rules select lightweight checks for VLAN/config template #1');

// 3.3 Pre-flight evaluation with blockers (SSH failure + low storage + running job)
$targets = [
    ['device_id' => 1, 'hostname' => 'sw1.lan', 'target' => 'sw1.lan', 'ip' => '10.0.0.1', 'maintenance_state' => MaintenanceService::STATE_ACTIVE],
    ['device_id' => 2, 'hostname' => 'sw2.lan', 'target' => 'sw2.lan', 'ip' => '10.0.0.2', 'maintenance_state' => MaintenanceService::STATE_INACTIVE],
];
$snapshots = [
    1 => ['device_id' => 1, 'hostname' => 'sw1.lan', 'snmp_reachable' => true, 'critical_alerts' => 0, 'min_free_storage_pct' => 45.0],
    2 => ['device_id' => 2, 'hostname' => 'sw2.lan', 'snmp_reachable' => true, 'critical_alerts' => 0, 'min_free_storage_pct' => 4.2],
];
$runningTasks = [
    ['id' => 90, 'status' => 'running', 'limit' => 'sw2.lan'],
];
$report = PreflightService::evaluate(
    $targets,
    $snapshots,
    $runningTasks,
    $req2,
    30, // auto-maintenance covers sw2
    10.0,
    true,
    static fn (string $host): bool => $host === '10.0.0.1' // sw2 SSH fails
);
assertPf($report['ready'] === false && $report['blockerCount'] === 3,
    '3.3 PreflightService detects 3 blockers (SSH, low storage, running job) while maintenance passes');

// 3.3 All checks pass when issues are resolved
$snapshots[2]['min_free_storage_pct'] = 30.0;
$cleanReport = PreflightService::evaluate(
    $targets,
    $snapshots,
    [],
    $req2,
    30,
    10.0,
    true,
    static fn (string $host): bool => true
);
assertPf($cleanReport['ready'] === true && $cleanReport['blockerCount'] === 0,
    '3.3 PreflightService returns ready=true with 0 blockers when all required checks pass');

// 3.4 Automatic post-flight before/after snapshot diff
$before = [
    10 => [
        'device_id' => 10,
        'hostname' => 'core-sw1.lan',
        'snmp_reachable' => true,
        'firmware' => '8.10.93',
        'active_interfaces' => 46,
        'lldp_neighbors' => 12,
        'lacp_members' => 4,
        'cpu_percent' => 12.0,
        'critical_alerts' => 0,
    ],
];
$afterDegraded = [
    10 => [
        'device_id' => 10,
        'hostname' => 'core-sw1.lan',
        'snmp_reachable' => true,
        'firmware' => '8.10.95',
        'active_interfaces' => 46,
        'lldp_neighbors' => 12,
        'lacp_members' => 3, // dropped from 4 -> 3 (Fail)
        'cpu_percent' => 15.0,
        'critical_alerts' => 1, // increased 0 -> 1 (Fail)
    ],
];
$diffFail = DeviceStateSnapshotService::compareSnapshots($before, $afterDegraded);
assertPf($diffFail['passed'] === false && $diffFail['failedChecks'] === 2 && count($diffFail['devices']) === 1,
    '3.4 compareSnapshots flags LACP member drop and new critical alert as failed checks');

$afterHealthy = [
    10 => [
        'device_id' => 10,
        'hostname' => 'core-sw1.lan',
        'snmp_reachable' => true,
        'firmware' => '8.10.95',
        'active_interfaces' => 46,
        'lldp_neighbors' => 12,
        'lacp_members' => 4,
        'cpu_percent' => 15.0,
        'critical_alerts' => 0,
    ],
];
$diffPass = DeviceStateSnapshotService::compareSnapshots($before, $afterHealthy);
assertPf($diffPass['passed'] === true && $diffPass['failedChecks'] === 0,
    '3.4 compareSnapshots passes when SNMP, firmware, interfaces, LLDP, LACP, CPU, and alerts are healthy');

echo "All v0.16.0 pre-flight & post-flight tests passed.\n";
