<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Topology-aware wave planner (3.2) using LibreNMS LLDP/CDP `links` and
 * `device_relationships` tables:
 *   - Leaf-first (access -> distribution -> core) wave ordering
 *   - Anti-affinity so redundant core/distribution pairs never run in the same wave
 *   - Per-site (`location_id`) concurrency cap
 *   - Single-uplink device detection & warning
 */
class TopologyPlannerService
{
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
     * Build a topology-aware progressive wave plan (Canary -> Wave 1 -> Wave 2 -> ...).
     *
     * @param list<array{device_id:int,hostname:string,target:string,location_id?:int,location?:string,os?:string,hardware?:string}> $devices
     * @param list<array{local_device_id:int,remote_device_id:int,kind?:string}> $edges
     * @param array{
     *   canary_size?:int,
     *   wave_sizes?:list<int>,
     *   max_per_site?:int,
     *   leaf_first?:bool,
     *   protect_redundant_pairs?:bool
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
     *   protectedPairs:list<array{a:int,b:int,a_name:string,b_name:string}>,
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
        $leafFirst = ! array_key_exists('leaf_first', $options) || ! empty($options['leaf_first']);
        $protectPairs = ! array_key_exists('protect_redundant_pairs', $options) || ! empty($options['protect_redundant_pairs']);

        $byId = [];
        foreach ($devices as $d) {
            $id = (int) ($d['device_id'] ?? 0);
            if ($id > 0) {
                $byId[$id] = [
                    'device_id' => $id,
                    'hostname' => (string) ($d['hostname'] ?? "device-{$id}"),
                    'target' => (string) ($d['target'] ?? $d['hostname'] ?? ''),
                    'location_id' => (int) ($d['location_id'] ?? 0),
                    'location' => trim((string) ($d['location'] ?? '')),
                    'os' => (string) ($d['os'] ?? ''),
                    'hardware' => (string) ($d['hardware'] ?? ''),
                ];
            }
        }
        if ($byId === []) {
            return ['waves' => [], 'singleUplinkIds' => [], 'protectedPairs' => [], 'warnings' => []];
        }

        // Build adjacency & parent-child maps
        $neighbors = [];
        $childrenCount = [];
        $parentsOf = [];
        foreach (array_keys($byId) as $id) {
            $neighbors[$id] = [];
            $childrenCount[$id] = 0;
            $parentsOf[$id] = [];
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
                }
                if (isset($parentsOf[$a])) {
                    $parentsOf[$a][$b] = true;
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

        // Detect redundant pairs (core/dist pairs that share a naming stem like dist-a/dist-b or core-01/core-02,
        // or are directly peer-linked at the same distribution/core tier).
        $conflictMap = [];
        $protectedPairs = [];
        $pairSeen = [];
        if ($protectPairs) {
            $infraIds = array_values(array_filter(array_keys($byId), static fn (int $id): bool => $tierOf[$id] >= 1));
            $countInfra = count($infraIds);
            for ($i = 0; $i < $countInfra; $i++) {
                for ($j = $i + 1; $j < $countInfra; $j++) {
                    $a = $infraIds[$i];
                    $b = $infraIds[$j];
                    if ($tierOf[$a] !== $tierOf[$b]) {
                        continue;
                    }
                    $peerLinked = isset($neighbors[$a][$b]);
                    $sameStem = self::looksLikeRedundantPair($byId[$a]['hostname'], $byId[$b]['hostname']);
                    if ($peerLinked || $sameStem) {
                        $conflictMap[$a][$b] = true;
                        $conflictMap[$b][$a] = true;
                        $key = min($a, $b).':'.max($a, $b);
                        if (! isset($pairSeen[$key])) {
                            $pairSeen[$key] = true;
                            $protectedPairs[] = [
                                'a' => $a,
                                'b' => $b,
                                'a_name' => $byId[$a]['hostname'],
                                'b_name' => $byId[$b]['hostname'],
                            ];
                        }
                    }
                }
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
            if ($waveIdx > 200) {
                break;
            }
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
            'warnings' => $warnings,
        ];
    }

    private static function looksLikeRedundantPair(string $hostA, string $hostB): bool
    {
        $norm = static function (string $h): string {
            $short = strtolower(explode('.', trim($h), 2)[0]);

            return (string) preg_replace('/[-_]?([ab]|0?[12])$/', '', $short);
        };
        $stemA = $norm($hostA);
        $stemB = $norm($hostB);

        return $stemA !== '' && $stemA === $stemB && strtolower($hostA) !== strtolower($hostB);
    }
}
