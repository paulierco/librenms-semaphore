<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FirmwareComplianceService.php';

use LibreNMS\Plugins\Semaphore\Services\FirmwareComplianceService;

function assertFw(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 7.1 Offline CSV import (air-gapped LibreNMS environment)
$csv = <<<'CSV'
os,platform_label,model_pattern,approved_version,min_supported_version,image_filename,image_sha256,cve_notes
aos8,Alcatel AOS8,*,8.10.95,8.9.200,Uos.img,0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef,Fixes CVE-2025-0001
iosxe,Cisco IOS-XE,C9300*,17.9.4,17.6.1,cat9k_iosxe.17.09.04.SPA.bin,,Recommended Gold Star
CSV;
$csvPolicies = FirmwareComplianceService::parseOfflineImport($csv);
assertFw(count($csvPolicies) === 2 && $csvPolicies[0]['os'] === 'aos8' && $csvPolicies[1]['model_pattern'] === 'C9300*',
    '7.x Offline CSV catalog import validates and normalizes policies + SHA-256');

// 7.2 Offline JSON import
$json = json_encode(['policies' => [['os' => 'arubaos-cx', 'platform_label' => 'Aruba CX', 'approved_version' => '10.13.1000', 'min_supported_version' => '10.10.0']]]);
$jsonPolicies = FirmwareComplianceService::parseOfflineImport((string) $json);
assertFw(count($jsonPolicies) === 1 && $jsonPolicies[0]['os'] === 'arubaos-cx',
    '7.x Offline JSON catalog import parses approved firmware matrix');

// 7.3 Invalid SHA-256 rejected
try {
    FirmwareComplianceService::validatePolicy(['os' => 'aos8', 'approved_version' => '8.10.95', 'image_sha256' => 'not-a-sha256']);
    assertFw(false, '7.x Invalid image SHA-256 must be rejected');
} catch (InvalidArgumentException) {
    assertFw(true, '7.x Invalid image SHA-256 checksum rejected');
}

// 7.4 Fleet compliance evaluation across approved, upgrade_recommended, unsupported, and unknown
$policies = array_merge($csvPolicies, $jsonPolicies);
$devices = [
    ['device_id' => 1, 'hostname' => 'sw-aos8-ok', 'os' => 'aos8', 'hardware' => 'OS6860N-P48Z', 'version' => '8.10.95.R01', 'location' => 'Plant-A'],
    ['device_id' => 2, 'hostname' => 'sw-aos8-rec', 'os' => 'aos8', 'hardware' => 'OS6860N-P48Z', 'version' => '8.9.250.R02', 'location' => 'Plant-A'],
    ['device_id' => 3, 'hostname' => 'sw-aos8-vuln', 'os' => 'aos8', 'hardware' => 'OS6860-P24', 'version' => '8.7.100.R01', 'location' => 'Plant-B'],
    ['device_id' => 4, 'hostname' => 'sw-cisco-ok', 'os' => 'iosxe', 'hardware' => 'C9300-48P', 'version' => '17.9.4a', 'location' => 'Plant-A'],
    ['device_id' => 5, 'hostname' => 'sw-unknown', 'os' => 'generic', 'hardware' => 'Unknown', 'version' => '', 'location' => 'Lab'],
];
$report = FirmwareComplianceService::evaluateFleet($devices, $policies);
assertFw($report['total'] === 5
    && $report['counts']['approved'] === 2
    && $report['counts']['upgrade_recommended'] === 1
    && $report['counts']['unsupported'] === 1
    && $report['counts']['unknown'] === 1
    && $report['compliancePercent'] === 40.0
    && $report['nonCompliantDeviceIds'] === [2, 3],
    '7.x evaluateFleet classifies approved, upgrade_recommended, unsupported, and unknown accurately with platform stats');

echo "All v0.21.0 firmware compliance tests passed.\n";
