<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/TopologyPlannerService.php';
require_once __DIR__.'/../src/Services/RolloutService.php';

use LibreNMS\Plugins\Semaphore\Services\RolloutService;
use LibreNMS\Plugins\Semaphore\Services\TopologyPlannerService;

function assertRo(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 3.2 Topology-aware wave planning:
// Core router -> Dist-A & Dist-B (redundant pair) -> SW1, SW2, SW3, SW4 (access switches)
$devices = [
    ['device_id' => 1, 'hostname' => 'core-01', 'target' => 'core-01', 'location_id' => 10, 'location' => 'Plant-A'],
    ['device_id' => 2, 'hostname' => 'dist-a', 'target' => 'dist-a', 'location_id' => 10, 'location' => 'Plant-A'],
    ['device_id' => 3, 'hostname' => 'dist-b', 'target' => 'dist-b', 'location_id' => 10, 'location' => 'Plant-A'],
    ['device_id' => 4, 'hostname' => 'sw-01', 'target' => 'sw-01', 'location_id' => 10, 'location' => 'Plant-A'],
    ['device_id' => 5, 'hostname' => 'sw-02', 'target' => 'sw-02', 'location_id' => 10, 'location' => 'Plant-A'],
    ['device_id' => 6, 'hostname' => 'sw-03', 'target' => 'sw-03', 'location_id' => 20, 'location' => 'Plant-B'],
    ['device_id' => 7, 'hostname' => 'sw-04', 'target' => 'sw-04', 'location_id' => 20, 'location' => 'Plant-B'],
];

$edges = [
    ['local_device_id' => 2, 'remote_device_id' => 1, 'kind' => 'parent'],
    ['local_device_id' => 3, 'remote_device_id' => 1, 'kind' => 'parent'],
    ['local_device_id' => 2, 'remote_device_id' => 3, 'kind' => 'lldp'], // redundant peer link
    ['local_device_id' => 4, 'remote_device_id' => 2, 'kind' => 'parent'],
    ['local_device_id' => 5, 'remote_device_id' => 2, 'kind' => 'parent'],
    ['local_device_id' => 6, 'remote_device_id' => 3, 'kind' => 'parent'],
    ['local_device_id' => 7, 'remote_device_id' => 3, 'kind' => 'parent'],
];

$plan = TopologyPlannerService::buildPlan($devices, $edges, [
    'canary_size' => 2,
    'wave_sizes' => [2, 10],
    'max_per_site' => 1,
    'leaf_first' => true,
    'protect_redundant_pairs' => true,
]);

// 1. Canary contains 2 access switches — 1 from Plant-A and 1 from Plant-B (respecting max_per_site=1)
assertRo($plan['waves'][0]['label'] === 'Canary'
    && $plan['waves'][0]['tier'] === 'access'
    && count($plan['waves'][0]['device_ids']) === 2
    && count(array_unique(array_column($plan['waves'][0]['devices'], 'location_id'))) === 2,
    '3.1+3.2 Canary wave selects 2 access switches across separate sites (max_per_site=1)');

// 2. Redundant distribution pair (dist-a & dist-b) MUST be in different waves
$waveOf = [];
foreach ($plan['waves'] as $w) {
    foreach ($w['device_ids'] as $did) {
        $waveOf[$did] = $w['index'];
    }
}
assertRo($waveOf[2] !== $waveOf[3],
    '3.2 Redundant distribution pair (dist-a & dist-b) never placed in the same wave');

// 3. Leaf-first ordering: all access switches scheduled before distribution, and distribution before core
assertRo(max($waveOf[4], $waveOf[5], $waveOf[6], $waveOf[7]) < min($waveOf[2], $waveOf[3])
    && max($waveOf[2], $waveOf[3]) < $waveOf[1],
    '3.2 Leaf-first ordering schedules access -> distribution -> core in strict bottom-up waves');

// 4. Single-uplink detection flags sw-01..sw-04
assertRo(count($plan['singleUplinkIds']) === 4,
    '3.2 Single-uplink detection identifies all 4 single-homed access switches');

// 5. Protected pairs & extra approval on distribution/core waves
assertRo(count($plan['protectedPairs']) === 1
    && $plan['waves'][$waveOf[1]]['requires_extra_approval'] === true,
    '3.2 Protected pairs reported and core/distribution waves flagged for extra approval');

// 3.1 Wave sizes parser
assertRo(RolloutService::parseWaveSizes('10, 40, 150') === [10, 40, 150],
    '3.1 RolloutService::parseWaveSizes parses progressive wave sizes');

echo "All v0.18.0 topology & rolling deployment tests passed.\n";
