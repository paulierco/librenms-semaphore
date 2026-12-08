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
aos8,Alcatel AOS8,*,8.10.95.R01,8.9.200.R01,Uos.img,0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef,Fixes CVE-2025-0001
iosxe,Cisco IOS-XE,C9300*,"17.9.4, 17.9.4a",17.6.1,cat9k_iosxe.17.09.04.SPA.bin,,Recommended Gold Star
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
    FirmwareComplianceService::validatePolicy(['os' => 'aos8', 'approved_version' => '8.10.95.R01', 'image_sha256' => 'not-a-sha256']);
    assertFw(false, '7.x Invalid image SHA-256 must be rejected');
} catch (InvalidArgumentException) {
    assertFw(true, '7.x Invalid image SHA-256 checksum rejected');
}

// 2.7 High: Newer unapproved firmware releases MUST NOT be auto-approved
$iosPol = ['os' => 'iosxe', 'approved_version' => '17.9.4', 'min_supported_version' => '17.6.1'];
assertFw(FirmwareComplianceService::classifyVersion('17.9.3', $iosPol, 'iosxe') === FirmwareComplianceService::STATUS_UPGRADE_RECOMMENDED,
    '2.7 17.9.3 vs approved 17.9.4 -> upgrade_recommended');
assertFw(FirmwareComplianceService::classifyVersion('17.9.4', $iosPol, 'iosxe') === FirmwareComplianceService::STATUS_APPROVED,
    '2.7 17.9.4 vs approved 17.9.4 -> approved');
assertFw(FirmwareComplianceService::classifyVersion('17.12.1', $iosPol, 'iosxe') === FirmwareComplianceService::STATUS_UNAPPROVED
    && FirmwareComplianceService::classifyVersion('18.1.1', $iosPol, 'iosxe') === FirmwareComplianceService::STATUS_UNAPPROVED,
    '2.7 Newer unapproved releases (17.12.1, 18.1.1) are classified as unapproved, never auto-approved');

// 2.8 High: Alcatel-Lucent AOS6 & AOS8 .R01/.R02/.R03 revision comparison preserved
assertFw(FirmwareComplianceService::compareVendorVersions('aos8', '8.10.93.R01', '8.10.93.R02') < 0
    && FirmwareComplianceService::compareVendorVersions('aos8', '8.10.93.R02', '8.10.93.R03') < 0
    && FirmwareComplianceService::compareVendorVersions('aos6', '6.4.6.440.R01', '6.4.6.440.R02') < 0,
    '2.8 Alcatel-Lucent AOS6/AOS8 comparator preserves .R01/.R02/.R03 patch revisions');

$aosPol = ['os' => 'aos8', 'approved_version' => '8.10.93.R02', 'min_supported_version' => '8.10.93.R01'];
assertFw(FirmwareComplianceService::classifyVersion('8.10.93.R01', $aosPol, 'aos8') === FirmwareComplianceService::STATUS_UPGRADE_RECOMMENDED
    && FirmwareComplianceService::classifyVersion('8.10.93.R02', $aosPol, 'aos8') === FirmwareComplianceService::STATUS_APPROVED
    && FirmwareComplianceService::classifyVersion('8.10.93.R03', $aosPol, 'aos8') === FirmwareComplianceService::STATUS_UNAPPROVED,
    '2.8 AOS8 .R01/.R02/.R03 are distinguished accurately for compliance classification');

// 7.4 Fleet compliance evaluation across approved, upgrade_recommended, unapproved, unsupported, and unknown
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

// 2.13 Medium: Deterministic firmware policy matching regardless of input ordering
// Broad wildcard listed FIRST must NOT shadow a more specific wildcard or exact hardware model.
$orderedWildcardFirst = [
    ['os' => 'aos8', 'model_pattern' => '*', 'approved_version' => '8.10.90.R01'],
    ['os' => 'aos8', 'model_pattern' => 'OS6860*', 'approved_version' => '8.10.93.R01'],
    ['os' => 'aos8', 'model_pattern' => 'OS6860N*', 'approved_version' => '8.10.94.R01'],
    ['os' => 'aos8', 'model_pattern' => 'OS6860N-P24M', 'approved_version' => '8.10.95.R02'],
];
$orderedExactFirst = array_reverse($orderedWildcardFirst);

$mExact1 = FirmwareComplianceService::matchPolicy('aos8', 'OS6860N-P24M', $orderedWildcardFirst);
$mExact2 = FirmwareComplianceService::matchPolicy('aos8', 'OS6860N-P24M', $orderedExactFirst);
assertFw($mExact1 !== null && $mExact1['approved_version'] === '8.10.95.R02'
    && $mExact2 !== null && $mExact2['approved_version'] === '8.10.95.R02',
    '2.13 Exact hardware model match beats wildcard patterns regardless of policy order');

$mSpecificWild1 = FirmwareComplianceService::matchPolicy('aos8', 'OS6860N-P48Z', $orderedWildcardFirst);
$mSpecificWild2 = FirmwareComplianceService::matchPolicy('aos8', 'OS6860N-P48Z', $orderedExactFirst);
assertFw($mSpecificWild1 !== null && $mSpecificWild1['approved_version'] === '8.10.94.R01'
    && $mSpecificWild2 !== null && $mSpecificWild2['approved_version'] === '8.10.94.R01',
    '2.13 More specific wildcard (OS6860N*) beats broader wildcard (OS6860*) regardless of order');

$mFallback = FirmwareComplianceService::matchPolicy('aos8', 'OS6560-P24Z24', $orderedExactFirst);
assertFw($mFallback !== null && $mFallback['approved_version'] === '8.10.90.R01',
    '2.13 OS wildcard * acts as fallback when no specific model pattern matches');

echo "All v0.23.0 firmware compliance, vendor comparator & specificity tests passed.\n";
