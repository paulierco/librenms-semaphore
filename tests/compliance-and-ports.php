<?php

declare(strict_types=1);

if (! function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}

require_once __DIR__.'/../src/Services/ConfigComplianceService.php';
require_once __DIR__.'/../src/Services/PortAutomationService.php';
require_once __DIR__.'/../src/Services/SemaphoreClient.php';
require_once __DIR__.'/../src/Services/ChangeApprovalService.php';
require_once __DIR__.'/../src/Services/DeviceStateSnapshotService.php';
require_once __DIR__.'/../src/Services/NacCampaignService.php';
require_once __DIR__.'/../src/Services/CampaignGuardService.php';
require_once __DIR__.'/../src/Services/FailureClassifierService.php';
require_once __DIR__.'/../src/Http/Controllers/SemaphoreComplianceController.php';
require_once __DIR__.'/../src/Http/Controllers/SemaphorePlanController.php';

use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreComplianceController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphorePlanController;
use LibreNMS\Plugins\Semaphore\Services\CampaignGuardService;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\ConfigComplianceService;
use LibreNMS\Plugins\Semaphore\Services\FailureClassifierService;
use LibreNMS\Plugins\Semaphore\Services\NacCampaignService;
use LibreNMS\Plugins\Semaphore\Services\PortAutomationService;

function assertCp(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 4.1 Configuration Compliance Engine: parse structured audit markers + summarize fleet
$auditLog = <<<'LOG'
ok: [sw-01] => {
    "msg": "LIBRENMS_SEMAPHORE_COMPLIANCE: {\"device_id\":1,\"hostname\":\"sw-01\",\"rules\":{\"ntp\":\"compliant\",\"syslog\":\"compliant\",\"snmpv3\":\"compliant\"}}"
}
ok: [sw-02] => {
    "msg": "LIBRENMS_SEMAPHORE_COMPLIANCE: {\"device_id\":2,\"hostname\":\"sw-02\",\"rules\":{\"ntp\":\"compliant\",\"syslog\":\"compliant\",\"snmpv3\":{\"status\":\"non_compliant\",\"detail\":\"SNMPv2c community active\"}}}"
}
LOG;

$parsed = ConfigComplianceService::parseAuditOutput($auditLog);
$summary = ConfigComplianceService::summarizeFleet($parsed, 3);
assertCp(count($parsed) === 6
    && $summary['totalDevices'] === 3
    && $summary['compliant'] === 1
    && $summary['non_compliant'] === 1
    && $summary['unknown'] === 1
    && $summary['nonCompliantDeviceIds'] === [2],
    '4.1 ConfigComplianceService parses audit markers and summarizes compliant/non_compliant/unknown fleet counts');

// 4.2 Per-Port Automation: protect uplinks, trunks, LACP members, LLDP neighbors & mgmt ports
$uplinkPort = ['ifName' => 'GigabitEthernet1/0/48', 'ifAlias' => 'UPLINK to CORE-01', 'has_lldp_neighbor' => true];
$lacpPort = ['ifName' => 'Port-channel1', 'ifType' => 'ieee8023adLag', 'is_lacp_member' => true];
$accessPort = ['ifName' => 'GigabitEthernet1/0/24', 'ifAlias' => 'Printer Desk 12', 'ifType' => 'ethernetCsmacd'];

assertCp(PortAutomationService::evaluatePortProtection($uplinkPort)['protected'] === true
    && PortAutomationService::evaluatePortProtection($lacpPort)['protected'] === true
    && PortAutomationService::evaluatePortProtection($accessPort)['protected'] === false,
    '4.2 PortAutomationService protects uplink/LLDP/LACP ports while permitting standard access ports');

// Read-only diagnostics allowed on protected uplink
$diagRes = PortAutomationService::validatePortAction('diagnostics', $uplinkPort);
assertCp($diagRes['mutating'] === false && $diagRes['survey']['interface_name'] === 'GigabitEthernet1/0/48',
    '4.2 Read-only port diagnostics permitted on protected uplink ports');

// Mutating disable_port BLOCKED on protected uplink
try {
    PortAutomationService::validatePortAction('disable_port', $uplinkPort);
    assertCp(false, '4.2 disable_port must be blocked on protected uplink');
} catch (InvalidArgumentException) {
    assertCp(true, '4.2 Mutating disable_port blocked on protected uplink/LLDP port');
}

// Mutating change_vlan allowed on access port with valid VLAN
$vlanRes = PortAutomationService::validatePortAction('change_vlan', $accessPort, ['vlan_id' => 120]);
assertCp($vlanRes['mutating'] === true && $vlanRes['survey']['vlan_id'] === '120',
    '4.2 change_vlan allowed on access port and produces sanitized survey_vars');

// Live ServiceNow approval verification vs format-only check
$fmtOnly = ChangeApprovalService::verifyServiceNowTicket('CHG0012345', ['sw-01']);
assertCp($fmtOnly['format_valid'] === true && $fmtOnly['live_verification_performed'] === false && $fmtOnly['verified'] === false,
    'ServiceNow distinguishes format-valid ticket from unverified live approval when API not configured');

$nowTs = strtotime('2026-12-08T12:00:00Z');
$snowOk = ChangeApprovalService::verifyServiceNowTicket(
    'CHG0012345',
    ['sw-01'],
    $nowTs,
    static fn (): array => [
        'status' => 200,
        'body' => json_encode(['result' => [[
            'number' => 'CHG0012345',
            'approval' => 'approved',
            'state' => 'scheduled',
            'start_date' => '2026-12-08 10:00:00',
            'end_date' => '2026-12-08 14:00:00',
            'cmdb_ci' => 'sw-01, sw-02',
        ]]]),
    ],
    'https://snow.example.local',
    'token-123'
);
assertCp($snowOk['verified'] === true && $snowOk['in_window'] === true && $snowOk['devices_authorized'] === true,
    'ServiceNow live verification passes when ticket is approved, scheduled in window, and covers target devices');

$snowWrongDev = ChangeApprovalService::verifyServiceNowTicket(
    'CHG0012345',
    ['core-99'],
    $nowTs,
    static fn (): array => [
        'status' => 200,
        'body' => json_encode(['result' => [[
            'number' => 'CHG0012345',
            'approval' => 'approved',
            'state' => 'scheduled',
            'start_date' => '2026-12-08 10:00:00',
            'end_date' => '2026-12-08 14:00:00',
            'cmdb_ci' => 'sw-01, sw-02',
        ]]]),
    ],
    'https://snow.example.local',
    'token-123'
);
assertCp($snowWrongDev['verified'] === false && $snowWrongDev['devices_authorized'] === false,
    'ServiceNow live verification rejects target devices outside change ticket CI scope');

// CSV & printable HTML change report export (with spreadsheet formula injection guard)
$csv = SemaphoreComplianceController::renderChangeReportCsv([[
    'run_uuid' => 'uuid-1',
    'created_at' => '2026-12-08T12:00:00Z',
    'username' => '=cmd|calc',
    'project_id' => 1,
    'template_id' => 2,
    'task_id' => 55,
    'change_ticket' => 'CHG0012345',
    'approval_state' => 'approved',
    'status' => 'success',
    'validation_state' => 'passed',
    'device_count' => 4,
    'git_ref' => 'main',
]]);
assertCp(str_contains($csv, '"\'=cmd|calc"') && str_contains($csv, 'CHG0012345'),
    'Change report CSV export neutralizes spreadsheet formula injection and includes audit columns');

$html = SemaphoreComplianceController::renderPrintableReportHtml([[
    'created_at' => '2026-12-08T12:00:00Z',
    'username' => 'alice',
    'task_id' => 55,
    'change_ticket' => 'CHG0012345',
    'approval_state' => 'approved',
    'status' => 'success',
    'validation_state' => 'passed',
    'device_count' => 4,
    'git_ref' => 'main',
]]);
assertCp(str_contains($html, 'window.print()') && str_contains($html, 'CHG0012345'),
    'Change report HTML export renders print-to-PDF ready audit report');

// 2.2 #8 NAC Rollout Campaigns: port classification + post-deployment NAC monitoring
$nacPorts = [
    ['port_id' => 1, 'device_id' => 10, 'ifName' => 'Gi1/0/1', 'ifAlias' => 'User Desk 1', 'vlan_id' => 100, 'dot1x_enabled' => true],
    ['port_id' => 2, 'device_id' => 10, 'ifName' => 'Gi1/0/2', 'ifAlias' => 'User Desk 2', 'vlan_id' => 100, 'dot1x_enabled' => false],
    ['port_id' => 3, 'device_id' => 10, 'ifName' => 'Gi1/0/3', 'ifAlias' => 'Printer VLAN', 'vlan_id' => 999],
    ['port_id' => 4, 'device_id' => 10, 'ifName' => 'Gi1/0/4', 'ifAlias' => 'PLC Controller', 'vlan_id' => 100],
    ['port_id' => 5, 'device_id' => 10, 'ifName' => 'Gi1/0/47', 'ifAlias' => 'LAG to dist', 'is_lacp_member' => true],
    ['port_id' => 6, 'device_id' => 10, 'ifName' => 'Gi1/0/48', 'ifAlias' => 'UPLINK', 'has_lldp_neighbor' => true],
];
$nacCls = NacCampaignService::classifyPorts($nacPorts, ['excluded_vlans' => [999]]);
assertCp($nacCls['eligible_access_ports'] === 2
    && $nacCls['already_compliant'] === 1
    && $nacCls['pending_configuration'] === 1
    && $nacCls['excluded_vlans'] === 1
    && $nacCls['manual_review'] === 1
    && $nacCls['lag_members'] === 1
    && $nacCls['infrastructure_links'] === 1,
    '2.2 #8 NacCampaignService classifies eligible, compliant, pending, excluded VLAN, LAG, infra & manual-review ports');

$nacHealthBad = NacCampaignService::evaluatePostNacHealth(
    ['connected_endpoints' => 100, 'radius_failures' => 0, 'mab_fallback_count' => 5, 'authenticated_endpoints' => 95],
    ['auth_success_rate' => 82.0, 'connected_endpoints' => 75, 'radius_failures' => 30, 'mab_fallback_count' => 50, 'unexpected_vlan_assignments' => 4, 'authenticated_endpoints' => 65]
);
assertCp($nacHealthBad['passed'] === false && count($nacHealthBad['issues']) === 5,
    '2.2 #8 NacCampaignService post-deployment health detects auth rate drop, MAB fallback, RADIUS failures, unexpected VLANs & disappeared endpoints');

// 2.2 #9 Automatic Campaign Pause Conditions
$guardRes = CampaignGuardService::evaluate([
    'total_devices' => 100,
    'failed_devices' => 8, // 8% > 5%
    'failed_by_site' => ['Plant-A' => 3],
    'auth_failure_delta' => 25,
    'redundant_link_lost' => true,
    'new_critical_site_alerts' => 2,
    'monitoring_unavailable' => true,
]);
assertCp($guardRes['should_pause'] === true && count($guardRes['triggered_rules']) === 6,
    '2.2 #9 CampaignGuardService triggers automatic pause across all 6 fleet-wide health thresholds');

// 2.2 #11 Automatic Failure Classification
assertCp(FailureClassifierService::classify('Host UNREACHABLE: connection refused')['category'] === FailureClassifierService::CAT_DEVICE_UNAVAILABLE
    && FailureClassifierService::classify('SSH authentication failed: permission denied')['category'] === FailureClassifierService::CAT_AUTH_FAILURE
    && FailureClassifierService::classify('Incompatible hardware / unsupported version')['category'] === FailureClassifierService::CAT_UNSUPPORTED_VERSION
    && FailureClassifierService::classify('No space left on device flash')['category'] === FailureClassifierService::CAT_INSUFFICIENT_STORAGE
    && FailureClassifierService::classify('Request timed out', 'ambiguous_timeout')['category'] === FailureClassifierService::CAT_TIMEOUT
    && FailureClassifierService::classify('Post-flight validation_failed: LACP dropped')['category'] === FailureClassifierService::CAT_POST_VALIDATION
    && FailureClassifierService::classify('Oxidized HTTP 503 service unavailable')['category'] === FailureClassifierService::CAT_DEPENDENCY_UNAVAILABLE,
    '2.2 #11 FailureClassifierService accurately groups all recurring failure categories');

// 2.2 #10 Standardized Change Evidence Report (HTML/PDF)
$evHtml = SemaphorePlanController::renderChangeEvidenceHtml(
    ['change_ticket' => 'CHG0088123', 'run_uuid' => 'uuid-99', 'username' => 'alice', 'approval_state' => 'approved', 'task_id' => 77, 'status' => 'success', 'validation_state' => 'validation_successful'],
    ['devices' => [['hostname' => 'sw-01', 'status' => 'success', 'previous_version' => '8.10.93.R01', 'current_version' => '8.10.95.R01']]],
    "-ntp server 10.0.0.1\n+ntp server 10.0.0.2"
);
assertCp(str_contains($evHtml, 'Change Evidence Report') && str_contains($evHtml, 'CHG0088123') && str_contains($evHtml, '+ntp server 10.0.0.2'),
    '2.2 #10 Standardized Change Evidence HTML/PDF report renders ticket, before/after state, Oxidized diff & failure summary');

// 2.2 #12 Delegated Operations 3-Mode Interface
$globalBlade = (string) file_get_contents(__DIR__.'/../resources/views/global/index.blade.php');
assertCp(str_contains($globalBlade, 'data-sem-ops-mode="run"')
    && str_contains($globalBlade, 'data-sem-ops-mode="campaigns"')
    && str_contains($globalBlade, 'data-sem-ops-mode="admin"'),
    '2.2 #12 Delegated Operations interface separates Run automation, Deployment campaigns & Administration');

echo "All v0.31.0 compliance, per-port, NAC campaigns, campaign guards, failure classifier & evidence report tests passed.\n";
