<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/MaintenanceService.php';

use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;

function assertMaint(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

$candidates = [
    ['device_id' => 1, 'target' => 'sw1.lan', 'in_maintenance' => true],
    ['device_id' => 2, 'target' => 'sw2.lan', 'in_maintenance' => false],
    ['device_id' => 3, 'target' => 'sw3.lan', 'in_maintenance' => false],
];

// 1. Exclude devices already in LibreNMS maintenance.
$excl = MaintenanceService::evaluateTargets($candidates, true, false, 0, false, false);
assertMaint(count($excl['eligible']) === 2 && $excl['excluded'] === ['sw1.lan']
    && $excl['uncoveredIds'] === [2, 3] && $excl['blockedByRequire'] === false,
    'evaluateTargets excludes devices already in maintenance and tracks uncovered IDs');

// 2. Require maintenance blocks disruptive non-dry-run job when any eligible host is uncovered and auto-maint=0.
$blocked = MaintenanceService::evaluateTargets($candidates, false, true, 0, true, false);
assertMaint($blocked['blockedByRequire'] === true && $blocked['uncoveredIds'] === [2, 3],
    'evaluateTargets blocks disruptive non-dry-run job when require_maintenance=true and uncovered hosts exist');

// 3. Auto-maintenance > 0 satisfies require_maintenance and only schedules uncovered IDs.
$autoOk = MaintenanceService::evaluateTargets($candidates, false, true, 30, true, false);
assertMaint($autoOk['blockedByRequire'] === false && $autoOk['uncoveredIds'] === [2, 3],
    'evaluateTargets allows disruptive job when auto_maintenance_minutes > 0 and only covers uncovered hosts');

// 4. Dry-run is never blocked by require_maintenance.
$dryOk = MaintenanceService::evaluateTargets($candidates, false, true, 0, true, true);
assertMaint($dryOk['blockedByRequire'] === false,
    'evaluateTargets never blocks dry-run jobs under require_maintenance');

// 5. Device already in maintenance is not blocked even when auto_maintenance_minutes=0.
$alreadyCovered = MaintenanceService::evaluateTargets([
    ['device_id' => 1, 'target' => 'sw1.lan', 'in_maintenance' => true],
], false, true, 0, true, false);
assertMaint($alreadyCovered['blockedByRequire'] === false && $alreadyCovered['uncoveredIds'] === [],
    'evaluateTargets allows disruptive job when device is already in LibreNMS maintenance');

// 6. Eligible targets keep device metadata (hostname/os/hardware) for template compatibility checks.
$meta = MaintenanceService::evaluateTargets([
    ['device_id' => 9, 'hostname' => 'sw9.lan', 'os' => 'aos6', 'hardware' => 'OS6350-P24', 'target' => 'sw9.lan', 'maintenance_state' => 'inactive'],
], false, false, 0, false, false);
assertMaint(
    ($meta['eligible'][0]['hostname'] ?? '') === 'sw9.lan'
    && ($meta['eligible'][0]['os'] ?? '') === 'aos6'
    && ($meta['eligible'][0]['hardware'] ?? '') === 'OS6350-P24',
    'evaluateTargets preserves hostname/os/hardware in eligible targets'
);

echo "All MaintenanceService v0.11.0 tests passed.\n";
