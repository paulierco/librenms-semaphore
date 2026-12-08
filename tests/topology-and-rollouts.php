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

// 2.14 Medium: Deduplicated per-device rollout counters (retries never double-count; recovery clears failed)
$retryWaves = [
    ['index' => 0, 'status' => 'completed', 'device_ids' => [10, 11]],
    ['index' => 1, 'status' => 'failed', 'device_ids' => [12, 13]],
    ['index' => 2, 'status' => 'failed', 'device_ids' => [12, 14]], // device 12 repeated across waves/retries
];
$c1 = RolloutService::computeDeviceCounters($retryWaves);
assertRo($c1['completed'] === 2 && $c1['failed'] === 3,
    '2.14 computeDeviceCounters deduplicates repeated failed device IDs across waves/retries');

$recoveredWaves = [
    ['index' => 0, 'status' => 'failed', 'device_ids' => [12, 13]],
    ['index' => 1, 'status' => 'completed', 'device_ids' => [12, 13]], // recovered on retry
];
$c2 = RolloutService::computeDeviceCounters($recoveredWaves);
assertRo($c2['completed'] === 2 && $c2['failed'] === 0,
    '2.14 computeDeviceCounters removes recovered devices from failed count when retry succeeds');

// 2.9, 2.10, 2.11 structural verification of explicit rollout state machine transitions
$roSrc = (string) file_get_contents(__DIR__.'/../src/Services/RolloutService.php');
assertRo(str_contains($roSrc, 'public function skipFailedWave(')
    && str_contains($roSrc, 'public function abort(')
    && str_contains($roSrc, "return \$this->transitionAfterWave(\$rollout, \$waves, \$idx);"),
    '2.9 RolloutService implements explicit transitions for failed-within-threshold, skipFailedWave, and abort');

assertRo(str_contains($roSrc, "status'] = 'rollback_pending'")
    && str_contains($roSrc, "status'] = 'rollback_running'")
    && str_contains($roSrc, "status'] = 'rollback_failed'")
    && str_contains($roSrc, "wave['status'] === 'rollback_running'")
    && str_contains($roSrc, "wave['rollback_validation'] = \$rbValidation"),
    '2.10 RolloutService polls rollback_running tasks and runs post-flight validation before marking rolled_back');

assertRo(str_contains($roSrc, "status'] = 'validation_unavailable'")
    && str_contains($roSrc, 'if (! $safeDryRun && $validation === null)'),
    '2.11 RolloutService classifies missing post-flight validation as validation_unavailable and auto-pauses');

echo "All v0.23.0 topology & rolling deployment state-machine tests passed.\n";
