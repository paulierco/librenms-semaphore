<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Topology-aware wave planner (3.2) using LibreNMS LLDP/CDP `links` and
 * `device_relationships` tables:
 *   - Leaf-first (access -> distribution -> core) wave ordering
 *   - Redundancy relationship hierarchy with source & confidence:
 *       1. admin_defined (high)
 *       2. nautobot (high — virtual chassis / redundancy group)
 *       3. discovered_network (medium — LLDP/CDP peer or shared downstream children)
 *       4. hostname_inference (low — -a/-b, 01/02, primary/secondary, active/standby)
 *   - Mandatory completeness invariant: every requested authorized device appears
 *     exactly once in the final plan, or the plan is explicitly rejected.
 *   - Per-site (`location_id`) concurrency cap & single-uplink detection.
 */
class TopologyPlannerService
{
    public const DEFAULT_MAX_WAVES = 2000;

    public const SOURCE_ADMIN = 'admin_defined';
    public const SOURCE_NAUTOBOT = 'nautobot';
    public const SOURCE_DISCOVERED = 'discovered_network';
    public const SOURCE_HOSTNAME = 'hostname_inference';

    /**
     * Load active LLDP/CDP links and parent/child relationships involving target device IDs.
     *
     * @param list<int> $deviceIds
     * @return list<array{local_device_id:int,remote_device_id:int,kind:string}>
     */
    public function loadTopologyEdges(array $deviceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || ! class_exists(DB::class) || ! class_exists(Schema::class)) {
            return [];
        }

        $edges = [];
        try {
            if (Schema::hasTable('links')) {
                $rows = DB::table('links')
                    ->where('active', 1)
                    ->where(static function ($q) use ($ids): void {
                        $q->whereIn('local_device_id', $ids)->orWhereIn('remote_device_id', $ids);
                    })
                    ->get(['local_device_id', 'remote_device_id']);
                foreach ($rows as $r) {
                    $a = (int) $r->local_device_id;
                    $b = (int) $r->remote_device_id;
                    if ($a > 0 && $b > 0 && $a !== $b) {
                        $edges[] = ['local_device_id' => $a, 'remote_device_id' => $b, 'kind' => 'lldp'];
                    }
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable('device_relationships')) {
                $rows = DB::table('device_relationships')
                    ->where(static function ($q) use ($ids): void {
                        $q->whereIn('parent_device_id', $ids)->orWhereIn('child_device_id', $ids);
                    })
                    ->get(['parent_device_id', 'child_device_id']);
                foreach ($rows as $r) {
                    $p = (int) $r->parent_device_id;
                    $c = (int) $r->child_device_id;
                    if ($p > 0 && $c > 0 && $p !== $c) {
                        $edges[] = ['local_device_id' => $c, 'remote_device_id' => $p, 'kind' => 'parent'];
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $edges;
    }

    /**
     * Parse administrator-defined redundant pair rules from config string like
     * "core01:core02,fw-east:fw-west" or "10:11,20:21".
     *
     * @return list<array{0:string,1:string}>
     */
    public static function parseExplicitPairs(?string $raw): array
    {
        $clean = trim((string) ($raw ?? ''));
        if ($clean === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $clean) as $entry) {
            $entry = trim($entry);
            if ($entry === '' || ! str_contains($entry, ':')) {
                continue;
            }
            [$a, $b] = explode(':', $entry, 2);
            $a = trim($a);
            $b = trim($b);
            if ($a !== '' && $b !== '' && strcasecmp($a, $b) !== 0) {
                $out[] = [$a, $b];
            }
        }

        return $out;
    }

    /**
     * Build a topology-aware progressive wave plan (Canary -> Wave 1 -> Wave 2 -> ...).
     *
     * Enforces mandatory completeness invariant: every requested authorized device must
     * appear exactly once in the final plan, or an InvalidArgumentException is thrown.
     *
     * @param list<array{
     *   device_id:int,
     *   hostname:string,
     *   target:string,
     *   location_id?:int,
     *   location?:string,
     *   os?:string,
     *   hardware?:string,
     *   virtual_chassis?:string,
     *   redundancy_group?:string
     * }> $devices
     * @param list<array{local_device_id:int,remote_device_id:int,kind?:string}> $edges
     * @param array{
     *   canary_size?:int,
     *   wave_sizes?:list<int>,
     *   max_per_site?:int,
     *   max_waves?:int,
     *   leaf_first?:bool,
     *   protect_redundant_pairs?:bool,
     *   explicit_pairs?:list<array{0:int|string,1:int|string}>,
     *   excluded_devices?:array<int,string>
     * } $options
     * @return array{
     *   waves:list<array{
     *     index:int,
     *     label:string,
     *     tier:string,
     *     requires_extra_approval:bool,
     *     device_ids:list<int>,
     *     targets:list<string>,
     *     devices:list<array<string,mixed>>
     *   }>,
     *   singleUplinkIds:list<int>,
     *   protectedPairs:list<array{a:int,b:int,a_name:string,b_name:string,source:string,confidence:string,detail:string}>,
     *   accounting:array{
     *     requested_device_ids:list<int>,
     *     planned_device_ids:list<int>,
     *     excluded_device_ids:list<int>,
     *     unplanned_device_ids:list<int>,
     *     duplicate_device_ids:list<int>,
     *     exclusion_reasons:array<int,string>,
     *     complete:bool
     *   },
     *   warnings:list<string>
     * }
     */
    public static function buildPlan(array $devices, array $edges = [], array $options = []): array
    {
        $canarySize = max(0, min(50, (int) ($options['canary_size'] ?? 2)));
        $waveSizes = array_values(array_filter(array_map('intval', is_array($options['wave_sizes'] ?? null) ? $options['wave_sizes'] : [10, 40, 150]), static fn (int $n): bool => $n > 0));
        if ($waveSizes === []) {
            $waveSizes = [10, 40, 150];
        }
        $maxPerSite = max(0, (int) ($options['max_per_site'] ?? 0));
        $maxWaves = max(1, min(10000, (int) ($options['max_waves'] ?? self::DEFAULT_MAX_WAVES)));
        $leafFirst = ! array_key_exists('leaf_first', $options) || ! empty($options['leaf_first']);
        $protectPairs = ! array_key_exists('protect_redundant_pairs', $options) || ! empty($options['protect_redundant_pairs']);

        $excludedReasons = [];
        if (is_array($options['excluded_devices'] ?? null)) {
            foreach ($options['excluded_devices'] as $exId => $reason) {
                if ((int) $exId > 0) {
                    $excludedReasons[(int) $exId] = trim((string) $reason) ?: 'Excluded by operator';
                }
            }
        }

        $byId = [];
        $requestedIds = [];
        foreach ($devices as $d) {
            $id = (int) ($d['device_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $requestedIds[$id] = true;
            if (isset($excludedReasons[$id])) {
                continue;
            }
            $byId[$id] = [
                'device_id' => $id,
                'hostname' => (string) ($d['hostname'] ?? "device-{$id}"),
                'target' => (string) ($d['target'] ?? $d['hostname'] ?? ''),
                'location_id' => (int) ($d['location_id'] ?? 0),
                'location' => trim((string) ($d['location'] ?? '')),
                'os' => (string) ($d['os'] ?? ''),
                'hardware' => (string) ($d['hardware'] ?? ''),
                'virtual_chassis' => trim((string) ($d['virtual_chassis'] ?? '')),
                'redundancy_group' => trim((string) ($d['redundancy_group'] ?? '')),
            ];
        }
        $requestedList = array_map('intval', array_keys($requestedIds));
        $excludedList = array_values(array_intersect($requestedList, array_map('intval', array_keys($excludedReasons))));

        if ($byId === []) {
            return [
                'waves' => [],
                'singleUplinkIds' => [],
                'protectedPairs' => [],
                'accounting' => [
                    'requested_device_ids' => $requestedList,
                    'planned_device_ids' => [],
                    'excluded_device_ids' => $excludedList,
                    'unplanned_device_ids' => [],
                    'duplicate_device_ids' => [],
                    'exclusion_reasons' => $excludedReasons,
                    'complete' => true,
                ],
                'warnings' => [],
            ];
        }

        // Build adjacency & parent-child maps
        $neighbors = [];
        $childrenCount = [];
        $childrenOf = [];
        foreach (array_keys($byId) as $id) {
            $neighbors[$id] = [];
            $childrenCount[$id] = 0;
            $childrenOf[$id] = [];
        }
        foreach ($edges as $e) {
            $a = (int) ($e['local_device_id'] ?? 0);
            $b = (int) ($e['remote_device_id'] ?? 0);
            $kind = (string) ($e['kind'] ?? 'lldp');
            if ($a <= 0 || $b <= 0 || $a === $b) {
                continue;
            }
            if (isset($neighbors[$a])) {
                $neighbors[$a][$b] = true;
            }
            if (isset($neighbors[$b])) {
                $neighbors[$b][$a] = true;
            }
            if ($kind === 'parent') {
                if (isset($childrenCount[$b])) {
                    $childrenCount[$b]++;
                    $childrenOf[$b][$a] = true;
                }
            }
        }

        // Classify each device into tier: access (0), distribution (1), core (2)
        $tierOf = [];
        $tierName = [0 => 'access', 1 => 'distribution', 2 => 'core'];
        $singleUplinkIds = [];
        foreach ($byId as $id => $d) {
            $hn = strtolower($d['hostname']);
            $deg = count($neighbors[$id]);
            $kids = $childrenCount[$id];

            if (preg_match('/(^|[-_.])(core|spine|border|cr)([-_.\d]|$)/', $hn)) {
                $tier = 2;
            } elseif (preg_match('/(^|[-_.])(dist|agg|distribution|dr)([-_.\d]|$)/', $hn) || $kids >= 2) {
                $tier = 1;
            } else {
                $tier = 0;
            }
            $tierOf[$id] = $tier;
            $byId[$id]['tier'] = $tierName[$tier];
            $byId[$id]['neighbor_count'] = $deg;
            $byId[$id]['single_uplink'] = ($deg === 1);
            if ($deg === 1) {
                $singleUplinkIds[] = $id;
            }
        }

        // Detect redundant pairs using strict hierarchy (admin_defined > nautobot > discovered_network > hostname_inference)
        $conflictMap = [];
        $protectedPairs = [];
        if ($protectPairs) {
            $pairCandidates = [];
            $registerPair = static function (int $a, int $b, string $source, string $confidence, int $priority, string $detail) use (&$pairCandidates, $byId): void {
                if ($a === $b || ! isset($byId[$a], $byId[$b])) {
                    return;
                }
                $lo = min($a, $b);
                $hi = max($a, $b);
                $key = "{$lo}:{$hi}";
                if (! isset($pairCandidates[$key]) || $priority > $pairCandidates[$key]['priority']) {
                    $pairCandidates[$key] = [
                        'a' => $lo,
                        'b' => $hi,
                        'a_name' => $byId[$lo]['hostname'],
                        'b_name' => $byId[$hi]['hostname'],
                        'source' => $source,
                        'confidence' => $confidence,
                        'detail' => $detail,
                        'priority' => $priority,
                    ];
                }
            };

            // Index hostnames & short names to device IDs for explicit pair matching
            $nameToId = [];
            foreach ($byId as $id => $d) {
                $nameToId[strtolower($d['hostname'])] = $id;
                $short = strtolower(explode('.', $d['hostname'], 2)[0]);
                $nameToId[$short] = $id;
            }

            // Tier 1 (Priority 4, high): Explicit administrator-defined relationships
            $explicitPairs = is_array($options['explicit_pairs'] ?? null) ? $options['explicit_pairs'] : [];
            if (function_exists('config')) {
                $cfgPairs = self::parseExplicitPairs((string) config('semaphore.redundant_pairs', ''));
                $explicitPairs = array_merge($explicitPairs, $cfgPairs);
            }
            foreach ($explicitPairs as $ep) {
                if (! is_array($ep) || count($ep) < 2) {
                    continue;
                }
                $resolveId = static function (int|string $ref) use ($byId, $nameToId): int {
                    if (is_int($ref) || (is_string($ref) && ctype_digit(trim($ref)))) {
                        $n = (int) $ref;

                        return isset($byId[$n]) ? $n : 0;
                    }
                    $k = strtolower(trim((string) $ref));

                    return $nameToId[$k] ?? 0;
                };
                $idA = $resolveId($ep[0]);
                $idB = $resolveId($ep[1]);
                if ($idA > 0 && $idB > 0 && $idA !== $idB) {
                    $registerPair($idA, $idB, self::SOURCE_ADMIN, 'high', 4, 'Explicit administrator-defined redundant pair');
                }
            }

            // Tier 2 (Priority 3, high): Nautobot virtual chassis or redundancy group
            $allIds = array_keys($byId);
            $countAll = count($allIds);
            for ($i = 0; $i < $countAll; $i++) {
                for ($j = $i + 1; $j < $countAll; $j++) {
                    $a = $allIds[$i];
                    $b = $allIds[$j];
                    $vcA = strtolower($byId[$a]['virtual_chassis']);
                    $vcB = strtolower($byId[$b]['virtual_chassis']);
                    if ($vcA !== '' && $vcA === $vcB) {
                        $registerPair($a, $b, self::SOURCE_NAUTOBOT, 'high', 3, "Nautobot virtual chassis '{$byId[$a]['virtual_chassis']}'");
                    }
                    $rgA = strtolower($byId[$a]['redundancy_group']);
                    $rgB = strtolower($byId[$b]['redundancy_group']);
                    if ($rgA !== '' && $rgA === $rgB) {
                        $registerPair($a, $b, self::SOURCE_NAUTOBOT, 'high', 3, "Nautobot redundancy group '{$byId[$a]['redundancy_group']}'");
                    }
                }
            }

            // Tier 3 (Priority 2, medium) & Tier 4 (Priority 1, low): Discovered network & hostname inference on infra tiers
            $infraIds = array_values(array_filter($allIds, static fn (int $id): bool => $tierOf[$id] >= 1));
            $countInfra = count($infraIds);
            for ($i = 0; $i < $countInfra; $i++) {
                for ($j = $i + 1; $j < $countInfra; $j++) {
                    $a = $infraIds[$i];
                    $b = $infraIds[$j];
                    if ($tierOf[$a] !== $tierOf[$b]) {
                        continue;
                    }
                    $peerLinked = isset($neighbors[$a][$b]);
                    $sharedKids = array_intersect_key($childrenOf[$a], $childrenOf[$b]);
                    if ($peerLinked || $sharedKids !== []) {
                        $detail = $peerLinked ? 'Direct LLDP/CDP peer link at same infrastructure tier' : 'Shared dual-homed downstream switches';
                        $registerPair($a, $b, self::SOURCE_DISCOVERED, 'medium', 2, $detail);
                    }
                    if (self::looksLikeRedundantPair($byId[$a]['hostname'], $byId[$b]['hostname'])) {
                        $registerPair($a, $b, self::SOURCE_HOSTNAME, 'low', 1, 'Inferred from matching hostname stem');
                    }
                }
            }

            // Also check hostname inference for HA/primary-secondary pairs at any tier (e.g. FW-PRIMARY/FW-SECONDARY, SW-A/SW-B)
            for ($i = 0; $i < $countAll; $i++) {
                for ($j = $i + 1; $j < $countAll; $j++) {
                    $a = $allIds[$i];
                    $b = $allIds[$j];
                    if (self::looksLikeExplicitHaHostnamePair($byId[$a]['hostname'], $byId[$b]['hostname'])) {
                        $registerPair($a, $b, self::SOURCE_HOSTNAME, 'low', 1, 'Inferred from HA naming convention (primary/secondary or active/standby)');
                    }
                }
            }

            foreach ($pairCandidates as $p) {
                $conflictMap[$p['a']][$p['b']] = true;
                $conflictMap[$p['b']][$p['a']] = true;
                unset($p['priority']);
                $protectedPairs[] = $p;
            }
        }

        // Order candidate pool: leaf-first (access -> distribution -> core), then deterministic hostname
        $pool = array_values($byId);
        usort($pool, static function (array $a, array $b) use ($tierOf, $leafFirst): int {
            if ($leafFirst) {
                $tCmp = $tierOf[$a['device_id']] <=> $tierOf[$b['device_id']];
                if ($tCmp !== 0) {
                    return $tCmp;
                }
            }

            return strcasecmp($a['hostname'], $b['hostname']);
        });

        // Allocate into waves honoring canary_size, progressive wave_sizes, anti-affinity, and max_per_site.
        $waves = [];
        $remaining = $pool;
        $waveIdx = 0;

        while ($remaining !== []) {
            if ($waveIdx >= $maxWaves) {
                throw new InvalidArgumentException(
                    'Rollout plan exceeded maximum allowed waves ('.$maxWaves.') with '.count($remaining).' device(s) still unplanned. Increase wave_sizes or max_waves.'
                );
            }

            $isCanary = ($waveIdx === 0 && $canarySize > 0 && count($pool) > $canarySize);
            if ($isCanary) {
                $cap = $canarySize;
            } else {
                $sizePos = $canarySize > 0 && count($pool) > $canarySize ? ($waveIdx - 1) : $waveIdx;
                $cap = $waveSizes[min(max(0, $sizePos), count($waveSizes) - 1)];
            }

            $chosen = [];
            $chosenIds = [];
            $siteCounts = [];
            $nextRemaining = [];
            $waveMaxTier = 0;

            foreach ($remaining as $dev) {
                $did = $dev['device_id'];
                if (count($chosen) >= $cap) {
                    $nextRemaining[] = $dev;
                    continue;
                }

                // Leaf-first isolation: don't mix core/dist into an access wave if access switches are in this wave
                if ($leafFirst && $chosen !== [] && $tierOf[$did] > $waveMaxTier) {
                    $nextRemaining[] = $dev;
                    continue;
                }

                // Anti-affinity check for redundant pairs
                $conflicts = false;
                if (isset($conflictMap[$did])) {
                    foreach ($chosenIds as $cid => $_) {
                        if (isset($conflictMap[$did][$cid])) {
                            $conflicts = true;
                            break;
                        }
                    }
                }
                if ($conflicts) {
                    $nextRemaining[] = $dev;
                    continue;
                }

                // Per-site concurrency cap
                $locKey = $dev['location_id'] > 0 ? (string) $dev['location_id'] : strtolower($dev['location']);
                if ($maxPerSite > 0 && $locKey !== '') {
                    if (($siteCounts[$locKey] ?? 0) >= $maxPerSite) {
                        $nextRemaining[] = $dev;
                        continue;
                    }
                }

                $chosen[] = $dev;
                $chosenIds[$did] = true;
                if ($locKey !== '') {
                    $siteCounts[$locKey] = ($siteCounts[$locKey] ?? 0) + 1;
                }
                $waveMaxTier = max($waveMaxTier, $tierOf[$did]);
            }

            // Safety valve: guarantee forward progress even if constraints were overly tight
            if ($chosen === [] && $nextRemaining !== []) {
                $chosen[] = array_shift($nextRemaining);
                $waveMaxTier = $tierOf[$chosen[0]['device_id']];
            }

            $label = $isCanary
                ? 'Canary'
                : 'Wave '.($canarySize > 0 && count($pool) > $canarySize ? $waveIdx : ($waveIdx + 1));
            $waves[] = [
                'index' => $waveIdx,
                'label' => $label,
                'tier' => $tierName[$waveMaxTier],
                'requires_extra_approval' => $waveMaxTier >= 1,
                'device_ids' => array_map(static fn (array $d): int => $d['device_id'], $chosen),
                'targets' => array_map(static fn (array $d): string => $d['target'], $chosen),
                'devices' => $chosen,
            ];

            $remaining = $nextRemaining;
            $waveIdx++;
        }

        // Mandatory completeness & uniqueness invariant verification
        $plannedIds = [];
        $seenCounts = [];
        foreach ($waves as $w) {
            foreach ($w['device_ids'] as $pid) {
                $plannedIds[] = (int) $pid;
                $seenCounts[$pid] = ($seenCounts[$pid] ?? 0) + 1;
            }
        }
        $duplicateIds = array_values(array_map('intval', array_keys(array_filter($seenCounts, static fn (int $c): bool => $c > 1))));
        $expectedIds = array_map('intval', array_keys($byId));
        $unplannedIds = array_values(array_diff($expectedIds, array_keys($seenCounts)));

        if ($unplannedIds !== [] || $duplicateIds !== []) {
            throw new InvalidArgumentException(
                'Rollout plan failed completeness invariant (unplanned='.count($unplannedIds).', duplicates='.count($duplicateIds).').'
            );
        }

        $warnings = [];
        if ($protectedPairs !== []) {
            $warnings[] = 'Protected '.count($protectedPairs).' redundant infrastructure pair(s) across separate waves.';
        }
        if ($singleUplinkIds !== []) {
            $warnings[] = count($singleUplinkIds).' device(s) have a single detected LLDP/CDP uplink — rebooting them will cause downstream isolation.';
        }

        return [
            'waves' => $waves,
            'singleUplinkIds' => $singleUplinkIds,
            'protectedPairs' => $protectedPairs,
            'accounting' => [
                'requested_device_ids' => $requestedList,
                'planned_device_ids' => $plannedIds,
                'excluded_device_ids' => $excludedList,
                'unplanned_device_ids' => [],
                'duplicate_device_ids' => [],
                'exclusion_reasons' => $excludedReasons,
                'complete' => true,
            ],
            'warnings' => $warnings,
        ];
    }

    /**
     * Build a pre-execution Deployment Simulation & Impact Preview summary (Section 2.2 #5):
     *   - Selected devices, locations, core / distribution / access counts
     *   - Redundant pairs, single-uplink devices, potentially affected endpoints
     *   - Estimated total duration (execution + soak per wave)
     *   - Missing recent Oxidized backups
     *   - Expandable per-wave operational impact breakdown
     *
     * @param array<string,mixed> $plan Output of TopologyPlannerService::buildPlan()
     * @param array{
     *   soak_minutes?:int,
     *   minutes_per_wave?:int,
     *   endpoints_by_device?:array<int,int>,
     *   missing_backup_device_ids?:list<int>
     * } $context
     * @return array{
     *   selected_devices:int,
     *   locations:int,
     *   core_switches:int,
     *   distribution_switches:int,
     *   access_switches:int,
     *   redundant_pairs:int,
     *   single_uplink_devices:int,
     *   affected_endpoints:int,
     *   estimated_duration_minutes:int,
     *   estimated_duration_human:string,
     *   missing_recent_backups:int,
     *   wave_impacts:list<array{
     *     index:int,
     *     label:string,
     *     tier:string,
     *     device_count:int,
     *     locations:list<string>,
     *     affected_endpoints:int,
     *     single_uplink_count:int,
     *     missing_backups:int,
     *     estimated_minutes:int,
     *     requires_extra_approval:bool
     *   }>
     * }
     */
    public static function buildImpactSummary(array $plan, array $context = []): array
    {
        $waves = is_array($plan['waves'] ?? null) ? $plan['waves'] : [];
        $soakMins = max(0, (int) ($context['soak_minutes'] ?? 0));
        $minsPerWave = max(1, (int) ($context['minutes_per_wave'] ?? 10));
        $endpointsByDev = is_array($context['endpoints_by_device'] ?? null) ? $context['endpoints_by_device'] : [];
        $missingBakMap = array_fill_keys(
            array_map('intval', is_array($context['missing_backup_device_ids'] ?? null) ? $context['missing_backup_device_ids'] : []),
            true
        );

        $selectedDevices = 0;
        $allLocations = [];
        $core = 0;
        $dist = 0;
        $access = 0;
        $totalEndpoints = 0;
        $totalMissingBak = 0;
        $totalMinutes = 0;
        $waveImpacts = [];
        $waveCount = count($waves);

        foreach ($waves as $i => $w) {
            $wDevs = is_array($w['devices'] ?? null) ? $w['devices'] : [];
            $wLocs = [];
            $wEndpoints = 0;
            $wSingle = 0;
            $wMissingBak = 0;

            foreach ($wDevs as $d) {
                $did = (int) ($d['device_id'] ?? 0);
                $selectedDevices++;
                $tier = (string) ($d['tier'] ?? 'access');
                if ($tier === 'core') {
                    $core++;
                } elseif ($tier === 'distribution') {
                    $dist++;
                } else {
                    $access++;
                }
                $loc = trim((string) ($d['location'] ?? ''));
                if ($loc !== '') {
                    $allLocations[strtolower($loc)] = $loc;
                    $wLocs[strtolower($loc)] = $loc;
                } elseif (! empty($d['location_id'])) {
                    $lk = 'site-'.(int) $d['location_id'];
                    $allLocations[$lk] = $lk;
                    $wLocs[$lk] = $lk;
                }
                $ep = (int) ($endpointsByDev[$did] ?? ($d['endpoint_count'] ?? 0));
                $wEndpoints += max(0, $ep);
                if (! empty($d['single_uplink'])) {
                    $wSingle++;
                }
                if (isset($missingBakMap[$did])) {
                    $wMissingBak++;
                }
            }

            $totalEndpoints += $wEndpoints;
            $totalMissingBak += $wMissingBak;
            $waveDur = $minsPerWave + ($i < $waveCount - 1 ? $soakMins : 0);
            $totalMinutes += $waveDur;

            $waveImpacts[] = [
                'index' => (int) ($w['index'] ?? $i),
                'label' => (string) ($w['label'] ?? 'Wave '.($i + 1)),
                'tier' => (string) ($w['tier'] ?? 'access'),
                'device_count' => count($wDevs),
                'locations' => array_values($wLocs),
                'affected_endpoints' => $wEndpoints,
                'single_uplink_count' => $wSingle,
                'missing_backups' => $wMissingBak,
                'estimated_minutes' => $waveDur,
                'requires_extra_approval' => ! empty($w['requires_extra_approval']),
            ];
        }

        $hrs = intdiv($totalMinutes, 60);
        $remMins = $totalMinutes % 60;
        $human = $hrs > 0 ? "{$hrs}h {$remMins}m" : "{$remMins}m";

        return [
            'selected_devices' => $selectedDevices,
            'locations' => count($allLocations),
            'core_switches' => $core,
            'distribution_switches' => $dist,
            'access_switches' => $access,
            'redundant_pairs' => count(is_array($plan['protectedPairs'] ?? null) ? $plan['protectedPairs'] : []),
            'single_uplink_devices' => count(is_array($plan['singleUplinkIds'] ?? null) ? $plan['singleUplinkIds'] : []),
            'affected_endpoints' => $totalEndpoints,
            'estimated_duration_minutes' => $totalMinutes,
            'estimated_duration_human' => $human,
            'missing_recent_backups' => $totalMissingBak,
            'wave_impacts' => $waveImpacts,
        ];
    }

    private static function looksLikeRedundantPair(string $hostA, string $hostB): bool
    {
        $norm = static function (string $h): string {
            $short = strtolower(explode('.', trim($h), 2)[0]);

            return (string) preg_replace('/[-_]?(primary|secondary|pri|sec|active|standby|[ab]|0?[12])$/', '', $short);
        };
        $stemA = $norm($hostA);
        $stemB = $norm($hostB);

        return $stemA !== '' && $stemA === $stemB && strtolower($hostA) !== strtolower($hostB);
    }

    private static function looksLikeExplicitHaHostnamePair(string $hostA, string $hostB): bool
    {
        $pat = '/[-_]?(primary|secondary|pri|sec|active|standby)$/';
        $shortA = strtolower(explode('.', trim($hostA), 2)[0]);
        $shortB = strtolower(explode('.', trim($hostB), 2)[0]);
        if (! preg_match($pat, $shortA) || ! preg_match($pat, $shortB)) {
            return false;
        }
        $stemA = (string) preg_replace($pat, '', $shortA);
        $stemB = (string) preg_replace($pat, '', $shortB);

        return $stemA !== '' && $stemA === $stemB && $shortA !== $shortB;
    }
}
