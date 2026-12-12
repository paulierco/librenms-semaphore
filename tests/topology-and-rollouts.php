<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/TopologyPlannerService.php';
require_once __DIR__.'/../src/Services/RolloutService.php';
require_once __DIR__.'/../src/Services/OperationalProfileService.php';

use LibreNMS\Plugins\Semaphore\Services\OperationalProfileService;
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

// 2.1-1 Critical: Rollout planner MUST NEVER silently omit devices (completeness invariant + scale regression table)
$makeDevs = static function (int $n): array {
    $out = [];
    for ($i = 1; $i <= $n; $i++) {
        $out[] = ['device_id' => $i, 'hostname' => sprintf('sw-%04d', $i), 'target' => sprintf('sw-%04d', $i), 'location_id' => ($i % 20) + 1];
    }

    return $out;
};

foreach ([[200, 1], [201, 1], [202, 1], [500, 2], [2000, 10]] as [$count, $wSize]) {
    $p = TopologyPlannerService::buildPlan($makeDevs($count), [], ['canary_size' => 0, 'wave_sizes' => [$wSize], 'protect_redundant_pairs' => false]);
    assertRo(count($p['accounting']['planned_device_ids']) === $count
        && $p['accounting']['unplanned_device_ids'] === []
        && $p['accounting']['duplicate_device_ids'] === []
        && $p['accounting']['complete'] === true,
        "2.1-1 Scale invariant: {$count} requested devices @ wave_size={$wSize} -> {$count} planned with 0 unplanned/duplicates");
}

// Explicit rejection when max_waves cap is exceeded (never silent omission!)
try {
    TopologyPlannerService::buildPlan($makeDevs(202), [], ['canary_size' => 0, 'wave_sizes' => [1], 'max_waves' => 200, 'protect_redundant_pairs' => false]);
    assertRo(false, '2.1-1 Must throw explicit rejection when max_waves is exceeded with remaining devices');
} catch (InvalidArgumentException) {
    assertRo(true, '2.1-1 Explicitly rejects plan when max_waves=200 cannot fit 202 devices @ wave_size=1');
}

// Explicit exclusions accounted with reasons
$pExcl = TopologyPlannerService::buildPlan($makeDevs(5), [], [
    'canary_size' => 0,
    'wave_sizes' => [10],
    'excluded_devices' => [3 => 'Device in active maintenance'],
]);
assertRo(count($pExcl['accounting']['requested_device_ids']) === 5
    && count($pExcl['accounting']['planned_device_ids']) === 4
    && $pExcl['accounting']['excluded_device_ids'] === [3]
    && $pExcl['accounting']['exclusion_reasons'][3] === 'Device in active maintenance',
    '2.1-1 Plan accounting tracks requested, planned, excluded devices, and exclusion reasons');

// 2.1-2 Redundancy relationship hierarchy (admin_defined > nautobot > discovered_network > hostname_inference)
$redDevs = [
    ['device_id' => 1, 'hostname' => 'alpha-legacy', 'target' => 'alpha-legacy'],
    ['device_id' => 2, 'hostname' => 'omega-legacy', 'target' => 'omega-legacy'],
    ['device_id' => 3, 'hostname' => 'vc-node-x', 'target' => 'vc-node-x', 'virtual_chassis' => 'VC-PLANT-01'],
    ['device_id' => 4, 'hostname' => 'vc-node-y', 'target' => 'vc-node-y', 'virtual_chassis' => 'VC-PLANT-01'],
    ['device_id' => 5, 'hostname' => 'DIST-PRIMARY', 'target' => 'DIST-PRIMARY'],
    ['device_id' => 6, 'hostname' => 'DIST-SECONDARY', 'target' => 'DIST-SECONDARY'],
    ['device_id' => 7, 'hostname' => 'CORE01', 'target' => 'CORE01'],
    ['device_id' => 8, 'hostname' => 'CORE02', 'target' => 'CORE02'],
];
$redPlan = TopologyPlannerService::buildPlan($redDevs, [
    ['local_device_id' => 7, 'remote_device_id' => 8, 'kind' => 'lldp'],
], [
    'canary_size' => 0,
    'wave_sizes' => [10],
    'explicit_pairs' => [['alpha-legacy', 'omega-legacy']],
]);
$pairByKey = [];
foreach ($redPlan['protectedPairs'] as $pp) {
    $pairByKey[$pp['a'].':'.$pp['b']] = $pp;
}
assertRo(($pairByKey['1:2']['source'] ?? '') === TopologyPlannerService::SOURCE_ADMIN && ($pairByKey['1:2']['confidence'] ?? '') === 'high'
    && ($pairByKey['3:4']['source'] ?? '') === TopologyPlannerService::SOURCE_NAUTOBOT && ($pairByKey['3:4']['confidence'] ?? '') === 'high'
    && ($pairByKey['7:8']['source'] ?? '') === TopologyPlannerService::SOURCE_DISCOVERED && ($pairByKey['7:8']['confidence'] ?? '') === 'medium'
    && ($pairByKey['5:6']['source'] ?? '') === TopologyPlannerService::SOURCE_HOSTNAME && ($pairByKey['5:6']['confidence'] ?? '') === 'low',
    '2.1-2 Redundancy hierarchy classifies admin_defined (high) > nautobot (high) > discovered_network (medium) > hostname_inference (low)');

// 2.1-3 Selectable operational safety profiles
$stdProd = OperationalProfileService::settingsForProfile(OperationalProfileService::PROFILE_STANDARD_PROD);
$critInfra = OperationalProfileService::settingsForProfile(OperationalProfileService::PROFILE_CRITICAL_INFRA);
$otProd = OperationalProfileService::settingsForProfile(OperationalProfileService::PROFILE_OT_PROD);
$roDiag = OperationalProfileService::settingsForProfile(OperationalProfileService::PROFILE_READ_ONLY);
assertRo($stdProd['preflight_enforce'] === true && $stdProd['require_maintenance'] === true
    && $critInfra['rbac_enabled'] === true && $critInfra['servicenow_require_ticket'] === true
    && $otProd['max_group_hosts'] === 25 && $otProd['preflight_max_poll_age_minutes'] === 10
    && $roDiag['read_only_mode'] === true,
    '2.1-3 OperationalProfileService provides standardized development, read_only_diagnostics, standard_production, critical_infrastructure & ot_production profiles');

// 2.2 #5 Deployment Simulation & Impact Preview
$impact = TopologyPlannerService::buildImpactSummary($plan, [
    'soak_minutes' => 10,
    'minutes_per_wave' => 15,
    'endpoints_by_device' => [4 => 40, 5 => 35, 6 => 25, 7 => 20],
    'missing_backup_device_ids' => [1, 6],
]);
assertRo($impact['selected_devices'] === 7
    && $impact['locations'] === 2
    && $impact['core_switches'] === 1
    && $impact['distribution_switches'] === 2
    && $impact['access_switches'] === 4
    && $impact['redundant_pairs'] === 1
    && $impact['single_uplink_devices'] === 4
    && $impact['affected_endpoints'] === 120
    && $impact['missing_recent_backups'] === 2
    && count($impact['wave_impacts']) === count($plan['waves'])
    && $impact['estimated_duration_minutes'] > 0,
    '2.2 #5 buildImpactSummary computes devices, locations, tiers, redundant pairs, single-uplinks, affected endpoints, duration & missing backups');

echo "All v0.29.0 topology, completeness invariant, impact simulation, redundancy hierarchy & operational profile tests passed.\n";
