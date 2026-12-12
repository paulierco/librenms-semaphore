<?php

declare(strict_types=1);

if (! function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}

require_once __DIR__.'/../src/Services/MaintenanceService.php';
require_once __DIR__.'/../src/Services/OxidizedService.php';
require_once __DIR__.'/../src/Services/DeviceStateSnapshotService.php';
require_once __DIR__.'/../src/Services/PreflightService.php';
require_once __DIR__.'/../src/Services/StructuredResultService.php';
require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/TemplatePolicyService.php';
require_once __DIR__.'/../src/Services/FirmwareComplianceService.php';
require_once __DIR__.'/../src/Services/SiteCalendarService.php';
require_once __DIR__.'/../src/Services/PluginEcosystemService.php';

use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
use LibreNMS\Plugins\Semaphore\Services\FirmwareComplianceService;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\OxidizedService;
use LibreNMS\Plugins\Semaphore\Services\PluginEcosystemService;
use LibreNMS\Plugins\Semaphore\Services\PreflightService;
use LibreNMS\Plugins\Semaphore\Services\SiteCalendarService;
use LibreNMS\Plugins\Semaphore\Services\StructuredResultService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;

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

// 4.8 Multi-stage firmware upgrade plan (4 stages with intermediate hop vs 3 stages direct)
$multiPlan = FirmwareComplianceService::buildMultiStagePlan(
    ['device_id' => 101, 'hostname' => 'sw-old-aos8', 'os' => 'aos8', 'version' => '8.7.100.R01'],
    $lcPol
);
$directPlan = FirmwareComplianceService::buildMultiStagePlan(
    ['device_id' => 102, 'hostname' => 'sw-mid-aos8', 'os' => 'aos8', 'version' => '8.9.250.R01'],
    $lcPol
);
assertNet($multiPlan['multi_hop'] === true && count($multiPlan['stages']) === 4
    && $multiPlan['stages'][1]['key'] === 'intermediate_upgrade'
    && $multiPlan['stages'][1]['target_version'] === '8.9.200.R01'
    && $directPlan['multi_hop'] === false && count($directPlan['stages']) === 3,
    '4.8 buildMultiStagePlan generates 4-stage intermediate hop plan when below intermediate version and 3-stage direct plan otherwise');

// 4.9 Site-level change calendar (timezone, overnight hours, blackout/holiday, concurrency, emergency override)
$calRules = [
    SiteCalendarService::validateRule([
        'location_pattern' => '*',
        'timezone' => 'UTC',
        'allowed_days' => 'Sat,Sun',
        'allowed_start_hour' => 0,
        'allowed_end_hour' => 6,
    ]),
    SiteCalendarService::validateRule([
        'location_pattern' => 'Plant-DE-*',
        'timezone' => 'Europe/Berlin',
        'allowed_days' => 'Sat,Sun',
        'allowed_start_hour' => 22,
        'allowed_end_hour' => 5, // overnight window: 22:00 - 05:00 CET
        'blackout_periods' => [
            ['start' => '2026-12-24', 'end' => '2026-12-26', 'reason' => 'Christmas Plant Freeze'],
        ],
        'max_concurrent_devices' => 4,
        'max_concurrent_locations' => 10,
        'critical_infrastructure' => true,
    ]),
];
$matchedCal = SiteCalendarService::matchRule('Plant-DE-Munich', $calRules);
assertNet($matchedCal !== null && $matchedCal['location_pattern'] === 'Plant-DE-*',
    '4.9 SiteCalendarService::matchRule picks most specific site glob over wildcard *');

// Saturday 23:30 Europe/Berlin (2026-12-12 22:30 UTC) -> inside overnight window
$satNight = strtotime('2026-12-12T22:30:00Z');
$winOk = SiteCalendarService::evaluateWindow('Plant-DE-Munich', $matchedCal, $satNight, 2, 3);
assertNet($winOk['allowed'] === true,
    '4.9 SiteCalendarService allows deployment inside site-local overnight maintenance window');

// Saturday 14:00 Europe/Berlin (2026-12-12 13:00 UTC) -> outside hours
$satDay = strtotime('2026-12-12T13:00:00Z');
$winDay = SiteCalendarService::evaluateWindow('Plant-DE-Munich', $matchedCal, $satDay);
assertNet($winDay['allowed'] === false && str_contains($winDay['reason'], 'Outside allowed maintenance hours'),
    '4.9 SiteCalendarService blocks deployment outside site-local maintenance hours');

// Christmas blackout (2026-12-26 02:00 Berlin = Saturday inside hours, but in blackout!)
$xmasTs = strtotime('2026-12-26T01:00:00Z');
$winBo = SiteCalendarService::evaluateWindow('Plant-DE-Munich', $matchedCal, $xmasTs);
assertNet($winBo['allowed'] === false && str_contains($winBo['reason'], 'Christmas Plant Freeze'),
    '4.9 SiteCalendarService blocks deployment during regional holiday/blackout period');

// Concurrency limit reached
$winConc = SiteCalendarService::evaluateWindow('Plant-DE-Munich', $matchedCal, $satNight, 4, 3);
assertNet($winConc['allowed'] === false && str_contains($winConc['reason'], 'Site concurrency limit'),
    '4.9 SiteCalendarService enforces per-site max_concurrent_devices limit');

// Emergency override requires non-empty justification
$winOvNoReason = SiteCalendarService::evaluateWindow('Plant-DE-Munich', $matchedCal, $xmasTs, 0, 0, true, '');
$winOvValid = SiteCalendarService::evaluateWindow('Plant-DE-Munich', $matchedCal, $xmasTs, 0, 0, true, 'INC991234 critical security patch');
assertNet($winOvNoReason['allowed'] === false && $winOvValid['allowed'] === true && $winOvValid['override_used'] === true,
    '4.9 SiteCalendarService emergency override requires audit justification and marks override_used=true');

// 4.10 Persistent background deployment controller & scheduler registration
$spSrc = (string) file_get_contents(__DIR__.'/../src/SemaphoreServiceProvider.php');
$roSrc = (string) file_get_contents(__DIR__.'/../src/Services/RolloutService.php');
$cmdSrc = (string) file_get_contents(__DIR__.'/../src/Console/Commands/SemaphoreRolloutTickCommand.php');
assertNet(str_contains($spSrc, "semaphore:rollout-tick")
    && str_contains($spSrc, '->everyMinute()')
    && str_contains($spSrc, '->withoutOverlapping(')
    && str_contains($roSrc, 'public function reconcileActiveRollouts(')
    && str_contains($roSrc, 'reconcileSubmittingWave(')
    && str_contains($cmdSrc, 'reconcileActiveRollouts('),
    '4.10 Persistent background deployment controller scheduled every minute with restart reconciliation');

// Section 5: Cross-Plugin Ecosystem Integration & Human-in-the-Loop AI Remediation Proposals
$ecoLinks = PluginEcosystemService::buildDeviceLinks(
    ['device_id' => 42, 'hostname' => 'sw-plant-01', 'ip' => '10.10.1.5'],
    ['task_id' => 99, 'started_at' => '2026-12-08T10:00:00Z', 'finished_at' => '2026-12-08T10:05:00Z'],
    static fn (string $r): bool => in_array($r, ['device.graylog', 'device.akvorado', 'device.webssh', 'device.mtr', 'device.ai'], true)
);
$plugins = array_column($ecoLinks, 'plugin');
assertNet(count($ecoLinks) === 6
    && in_array('librenms-graylog', $plugins, true)
    && in_array('librenms-akvorado', $plugins, true)
    && in_array('librenms-nautobot', $plugins, true)
    && in_array('librenms-webssh', $plugins, true)
    && in_array('librenms-mtr', $plugins, true)
    && in_array('librenms-ai', $plugins, true)
    && str_contains($ecoLinks[0]['url'], 'from=2026-12-08'),
    '5.x PluginEcosystemService builds contextual links for Graylog, Akvorado, Nautobot, WebSSH, MTR, and AI');

$aiProp = PluginEcosystemService::buildAiRemediationProposal(
    [
        'rationale' => 'Graylog shows LACP flapping and Akvorado traffic dropped 40% on sw-plant-01; recommend resetting PoE / bouncing port-channel.',
        'evidence_sources' => ['librenms-ai', 'librenms-graylog', 'librenms-akvorado'],
        'maintenance_minutes' => 30,
        'change_ticket' => 'CHG0099123',
    ],
    1,
    ['id' => 7, 'name' => 'Remediate LACP Flap'],
    ['risk' => TemplatePolicyService::RISK_HIGH],
    [42]
);
assertNet($aiProp['autonomous_execution_allowed'] === false
    && $aiProp['requires_human_approval'] === true
    && $aiProp['template_id'] === 7
    && $aiProp['device_ids'] === [42]
    && count($aiProp['evidence_sources']) === 3,
    '5.x AI remediation proposal prepares predefined template + params and strictly enforces human approval (no autonomous execution)');

$bundle = PluginEcosystemService::buildIncidentEvidenceBundle(
    [
        'run_uuid' => 'uuid-test-123',
        'project_id' => 1,
        'task_id' => 99,
        'template_id' => 7,
        'username' => 'alice',
        'change_ticket' => 'CHG0099123',
        'status' => 'success',
        'validation_state' => 'passed',
        'oxidized_revisions' => ['sw-plant-01' => ['before' => '1111111', 'after' => '2222222']],
        'created_at' => '2026-12-08T10:00:00Z',
    ],
    $structured,
    [['device_id' => 42, 'hostname' => 'sw-plant-01', 'ip' => '10.10.1.5']],
    static fn (): bool => true
);
assertNet($bundle['run_uuid'] === 'uuid-test-123'
    && $bundle['change_ticket'] === 'CHG0099123'
    && count($bundle['ecosystem_links'][0]['plugin_links']) === 6,
    '5.x Incident Evidence Bundle combines run metadata, structured results, Oxidized revisions & sibling plugin links');

// 4.x Task success vs Network success (5-state outcome classification + error delta + auth services)
$beforeNet = [
    1 => [
        'hostname' => 'sw-01',
        'snmp_reachable' => true,
        'last_polled' => '2026-12-12T04:00:00Z',
        'firmware' => '8.10.93.R01',
        'active_interfaces' => 24,
        'lldp_neighbors' => 2,
        'lacp_members' => 2,
        'port_errors' => 10,
        'auth_ok' => true,
        'critical_alerts' => 0,
    ],
];
$afterPending = [
    1 => array_merge($beforeNet[1], [
        'last_polled' => '2026-12-12T04:00:00Z', // still waiting for fresh poll
    ]),
];
$afterErrorSpike = [
    1 => array_merge($beforeNet[1], [
        'last_polled' => '2026-12-12T04:10:00Z',
        'firmware' => '8.10.93.R03',
        'port_errors' => 450, // +440 error spike!
        'auth_ok' => false,
    ]),
];
$afterAllOk = [
    1 => array_merge($beforeNet[1], [
        'last_polled' => '2026-12-12T04:10:00Z',
        'firmware' => '8.10.93.R03',
        'port_errors' => 12,
        'auth_ok' => true,
    ]),
];

$resPending = DeviceStateSnapshotService::compareSnapshots($beforeNet, $afterPending);
$resSpike = DeviceStateSnapshotService::compareSnapshots($beforeNet, $afterErrorSpike, ['expectedFirmware' => '8.10.93.R03']);
$resOk = DeviceStateSnapshotService::compareSnapshots($beforeNet, $afterAllOk, ['expectedFirmware' => '8.10.93.R03']);

assertNet(
    DeviceStateSnapshotService::classifyOutcome('success', null) === DeviceStateSnapshotService::OUTCOME_EXECUTION_SUCCESSFUL
    && $resPending['outcome'] === DeviceStateSnapshotService::OUTCOME_VALIDATION_PENDING
    && $resOk['outcome'] === DeviceStateSnapshotService::OUTCOME_VALIDATION_SUCCESSFUL
    && $resSpike['outcome'] === DeviceStateSnapshotService::OUTCOME_VALIDATION_FAILED
    && DeviceStateSnapshotService::classifyOutcome('ambiguous_timeout', null) === DeviceStateSnapshotService::OUTCOME_MANUAL_INVESTIGATION,
    '4.x Task vs Network success distinguishes all 5 explicit outcome states + detects port error spikes & auth degradation'
);

echo "All v0.29.0 network intelligence, Oxidized, structured results, outcomes, calendars, scheduler & ecosystem tests passed.\n";
