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
require_once __DIR__.'/../src/Services/ChangeApprovalService.php';
require_once __DIR__.'/../src/Http/Controllers/SemaphoreComplianceController.php';

use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreComplianceController;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\ConfigComplianceService;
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

echo "All v0.27.0 configuration compliance, per-port automation, ServiceNow verification & reporting tests passed.\n";
