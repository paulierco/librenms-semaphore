<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/MaintenanceService.php';
require_once __DIR__.'/../src/Services/OxidizedService.php';
require_once __DIR__.'/../src/Services/DeviceStateSnapshotService.php';
require_once __DIR__.'/../src/Services/PreflightService.php';
require_once __DIR__.'/../src/Services/StructuredResultService.php';
require_once __DIR__.'/../src/Services/FirmwareComplianceService.php';

use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
use LibreNMS\Plugins\Semaphore\Services\FirmwareComplianceService;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\OxidizedService;
use LibreNMS\Plugins\Semaphore\Services\PreflightService;
use LibreNMS\Plugins\Semaphore\Services\StructuredResultService;

function assertNet(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 4.3 Structured Ansible per-device results (both LIBRENMS_SEMAPHORE_RESULT marker & PLAY RECAP fallback)
$logOutput = <<<'LOG'
TASK [Emit structured result] *************************************************
ok: [SW-PLANT-01] => {
    "msg": "LIBRENMS_SEMAPHORE_RESULT: {\"device_id\":1234,\"hostname\":\"SW-PLANT-01\",\"status\":\"success\",\"changed\":true,\"previous_version\":\"8.10.93.R01\",\"current_version\":\"8.10.93.R03\",\"reboot_required\":true,\"validation\":{\"ssh\":\"passed\"}}"
}

PLAY RECAP ********************************************************************
SW-PLANT-01                : ok=5    changed=2    unreachable=0    failed=0    skipped=0
SW-PLANT-02                : ok=2    changed=0    unreachable=1    failed=0    skipped=0
SW-PLANT-03                : ok=3    changed=1    unreachable=0    failed=1    skipped=0
LOG;

$known = [
    ['device_id' => 1234, 'hostname' => 'SW-PLANT-01', 'target' => 'SW-PLANT-01'],
    ['device_id' => 1235, 'hostname' => 'SW-PLANT-02', 'target' => 'SW-PLANT-02'],
    ['device_id' => 1236, 'hostname' => 'SW-PLANT-03', 'target' => 'SW-PLANT-03'],
];
$valMock = [
    'passed' => true,
    'devices' => [[
        'device_id' => 1234,
        'metrics' => [
            ['key' => 'snmp_reachable', 'status' => 'pass'],
            ['key' => 'active_interfaces', 'status' => 'pass'],
            ['key' => 'lacp_members', 'status' => 'pass'],
        ],
    ]],
];

$structured = StructuredResultService::buildFromTaskOutput($logOutput, $known, null, null, $valMock);
assertNet($structured['summary']['total'] === 3
    && $structured['summary']['success'] === 1
    && $structured['summary']['unreachable'] === 1
    && $structured['summary']['failed'] === 1
    && $structured['failedDeviceIds'] === [1235, 1236]
    && $structured['devices'][0]['validation']['snmp'] === 'passed'
    && $structured['devices'][0]['validation']['ssh'] === 'passed'
    && $structured['devices'][0]['validation']['lacp'] === 'passed',
    '4.3 StructuredResultService merges JSON markers + PLAY RECAP + LibreNMS validation and extracts failedDeviceIds');

// 4.4 Advanced network-specific pre-flight checks (SNMP freshness, CPU/Mem, PSU, Oxidized backup)
$targets = [
    ['device_id' => 1, 'hostname' => 'sw-stale', 'target' => 'sw-stale', 'maintenance_state' => MaintenanceService::STATE_ACTIVE],
    ['device_id' => 2, 'hostname' => 'sw-healthy', 'target' => 'sw-healthy', 'maintenance_state' => MaintenanceService::STATE_ACTIVE],
];
$snaps = [
    1 => [
        'snmp_reachable' => true,
        'poll_age_minutes' => 45.0, // stale! (>15m)
        'cpu_percent' => 92.0,      // overloaded!
        'memory_percent' => 50.0,
        'psu_total' => 2,
        'psu_failed' => 1,          // failed PSU!
        'oxidized_fresh' => false,  // stale backup!
        'oxidized_status' => 'stale',
        'critical_alerts' => 0,
    ],
    2 => [
        'snmp_reachable' => true,
        'poll_age_minutes' => 2.5,
        'cpu_percent' => 18.0,
        'memory_percent' => 40.0,
        'psu_total' => 2,
        'psu_failed' => 0,
        'oxidized_fresh' => true,
        'oxidized_status' => 'fresh',
        'critical_alerts' => 0,
    ],
];
$pf = PreflightService::evaluate($targets, $snaps, [], ['snmp_reachability', 'snmp_freshness', 'cpu_memory', 'power_redundancy', 'backup_freshness']);
$byKey = [];
foreach ($pf['checks'] as $c) {
    $byKey[$c['key']] = $c;
}
assertNet(! $pf['ready']
    && $byKey['snmp_freshness']['status'] === 'fail'
    && $byKey['cpu_memory']['status'] === 'fail'
    && $byKey['power_redundancy']['status'] === 'fail'
    && $byKey['backup_freshness']['status'] === 'fail',
    '4.4 Advanced Pre-flight blocks stale SNMP poll, high CPU, failed PSU, and stale Oxidized backup');

// 4.5 Improved post-flight validation: detects stale pre-reboot poll & verifies expected firmware + stack recovery
$before = [
    10 => [
        'hostname' => 'sw-core-vc',
        'snmp_reachable' => true,
        'last_polled' => '2026-12-08T10:00:00Z',
        'firmware' => '8.10.93.R01',
        'active_interfaces' => 48,
        'lldp_neighbors' => 6,
        'lacp_members' => 4,
        'stack_members' => 4,
        'critical_alerts' => 0,
    ],
];
$afterStale = [
    10 => [
        'hostname' => 'sw-core-vc',
        'snmp_reachable' => true,
        'last_polled' => '2026-12-08T10:00:00Z', // SAME poll timestamp — stale!
        'firmware' => '8.10.93.R01',             // Firmware did NOT change!
        'active_interfaces' => 48,
        'lldp_neighbors' => 6,
        'lacp_members' => 4,
        'stack_members' => 3,                    // Missing VC member!
        'critical_alerts' => 0,
    ],
];
$diffStale = DeviceStateSnapshotService::compareSnapshots($before, $afterStale, ['expectedFirmware' => '8.10.93.R03']);
$mMap = [];
foreach ($diffStale['devices'][0]['metrics'] as $m) {
    $mMap[$m['key']] = $m['status'];
}
assertNet(! $diffStale['passed']
    && $mMap['fresh_poll'] === 'fail'
    && $mMap['firmware'] === 'fail'
    && $mMap['stack_members'] === 'fail',
    '4.5 Post-flight validation flags stale pre-reboot poll, unchanged firmware, and missing stack/VC members');

$afterGood = [
    10 => [
        'hostname' => 'sw-core-vc',
        'snmp_reachable' => true,
        'last_polled' => '2026-12-08T10:12:00Z',
        'firmware' => '8.10.93.R03',
        'active_interfaces' => 48,
        'lldp_neighbors' => 6,
        'lacp_members' => 4,
        'stack_members' => 4,
        'critical_alerts' => 0,
    ],
];
$diffGood = DeviceStateSnapshotService::compareSnapshots($before, $afterGood, ['expectedFirmware' => '8.10.93.R03']);
assertNet($diffGood['passed'] === true && $diffGood['failedChecks'] === 0,
    '4.5 Post-flight validation passes when fresh poll confirms expected firmware and full stack recovery');

// 4.6 Oxidized integration (freshness, on-demand trigger, revisions, and one-click diff)
$nowTs = strtotime('2026-12-08T12:00:00Z');
$oxCalls = [];
$ox = new OxidizedService('http://oxidized.local:8888', static function (string $method, string $url, array $payload) use (&$oxCalls): array {
    $oxCalls[] = [$method, $url];
    if (str_contains($url, '/node/show/sw-01')) {
        return ['status' => 200, 'body' => json_encode(['last' => ['status' => 'success', 'end' => '2026-12-08T10:00:00Z', 'oid' => '1111111aaaaaaa']])];
    }
    if (str_contains($url, '/node/next/sw-01')) {
        return ['status' => 200, 'body' => 'ok'];
    }
    if (str_contains($url, '/node/version.json')) {
        return ['status' => 200, 'body' => json_encode([['oid' => '2222222bbbbbbb', 'date' => '2026-12-08T12:01:00Z', 'message' => 'post-change']])];
    }
    if (str_contains($url, '/node/version/diffs')) {
        return ['status' => 200, 'body' => "-ntp server 10.0.0.1\n+ntp server 10.0.0.2\n"];
    }

    return ['status' => 404, 'body' => ''];
});

$freshRes = $ox->checkBackupFreshness('sw-01', 24, $nowTs);
$triggered = $ox->triggerBackup('sw-01', 'Pre-upgrade backup', 'alice');
$latestRev = $ox->latestRevision('sw-01');
$cfgDiff = $ox->getDiff('sw-01', '1111111aaaaaaa', '2222222bbbbbbb');
assertNet($freshRes['fresh'] === true && $freshRes['age_hours'] === 2.0 && $freshRes['revision'] === '1111111aaaaaaa'
    && $triggered === true
    && $latestRev !== null && $latestRev['oid'] === '2222222bbbbbbb'
    && str_contains((string) $cfgDiff, '+ntp server 10.0.0.2'),
    '4.6 OxidizedService verifies backup freshness, triggers backup, reads revisions, and fetches config diff');

// 4.7 Firmware lifecycle tracking (EoS/EoL warnings, multi-hop upgrade path, CVE severity)
$lcPol = FirmwareComplianceService::validatePolicy([
    'os' => 'aos8',
    'platform_label' => 'Alcatel AOS8',
    'model_pattern' => 'OS6860N*',
    'approved_version' => '8.10.95.R01',
    'min_supported_version' => '8.9.200.R01',
    'required_intermediate_version' => '8.9.200.R01',
    'min_bootloader_version' => '8.9.0.R01',
    'end_of_support_date' => '2026-06-30',
    'end_of_security_date' => '2027-02-01',
    'cve_severity' => 'critical',
    'local_image_location' => '/srv/tftp/aos8/Uos.img',
    'checksum_verified' => true,
]);
$path = FirmwareComplianceService::buildUpgradePath('8.7.100.R01', $lcPol, 'aos8');
$lcWarnings = FirmwareComplianceService::evaluateLifecycleWarnings($lcPol, '2026-12-08');
assertNet($path === ['8.7.100.R01', '8.9.200.R01', '8.10.95.R01']
    && count($lcWarnings) === 2
    && str_contains($lcWarnings[0], 'approaching')
    && str_contains($lcWarnings[1], 'reached')
    && $lcPol['cve_severity'] === 'critical'
    && $lcPol['checksum_verified'] === true,
    '4.7 Firmware lifecycle tracks multi-hop upgrade path, EoS/EoSec warnings, CVE severity, and local image metadata');

echo "All v0.24.0 network intelligence, Oxidized, structured results & lifecycle tests passed.\n";
