<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

/**
 * Firmware Campaign Management Service (Section 2.2 #7):
 * Aggregates fleet firmware compliance policies, active/recent rollouts, site locations,
 * multi-hop intermediate upgrade requirements, storage & checksum readiness, failure
 * categories, remaining site counts, estimated completion, and rollback readiness into
 * per-platform firmware campaign dashboards (e.g. OmniSwitch AOS8, OmniSwitch AOS6, Cisco IOS-XE).
 */
final class FirmwareCampaignService
{
    /**
     * Build campaign views grouped by OS/platform.
     *
     * @param list<array{device_id:int,hostname:string,os:string,hardware:string,version:string,location?:string,min_free_storage_pct?:?float}> $devices
     * @param list<array<string,mixed>> $policies
     * @param list<array<string,mixed>> $rollouts Active/recent rollouts from RolloutStore
     * @param array{minutes_per_device?:int,devices_per_wave?:int} $options
     * @return list<array{
     *   campaign:string,
     *   os:string,
     *   target_release:string,
     *   total:int,
     *   completed:int,
     *   failed:int,
     *   pending:int,
     *   percent_complete:float,
     *   hardware_compatibility:list<string>,
     *   required_intermediate_upgrades:int,
     *   intermediate_versions:list<string>,
     *   storage_requirements:array{min_free_pct:float,devices_low_storage:int,image_filename:string,checksum_verified:bool},
     *   maintenance_windows:string,
     *   failure_categories:array<string,int>,
     *   estimated_completion_minutes:int,
     *   estimated_completion_human:string,
     *   remaining_sites:int,
     *   rollback_readiness:string
     * }>
     */
    public static function buildCampaigns(
        array $devices,
        array $policies,
        array $rollouts = [],
        array $options = [],
    ): array {
        $minsPerWave = max(5, (int) ($options['minutes_per_wave'] ?? 20));
        $devsPerWave = max(1, (int) ($options['devices_per_wave'] ?? 15));

        // Index failed device IDs & failure categories from rollouts
        $failedDevices = [];
        $rollbackReadyByTpl = [];
        foreach ($rollouts as $ro) {
            $tplId = (int) ($ro['template_id'] ?? 0);
            if (! empty($ro['rollback_template_id'])) {
                $rollbackReadyByTpl[$tplId] = true;
            }
            foreach ((array) ($ro['waves'] ?? []) as $w) {
                $st = (string) ($w['status'] ?? '');
                if (in_array($st, ['failed', 'validation_failed', 'validation_unavailable', 'rollback_failed'], true)) {
                    $cat = match ($st) {
                        'validation_failed', 'validation_unavailable' => 'validation_failed',
                        'rollback_failed' => 'rollback_failed',
                        default => 'execution_failed',
                    };
                    foreach ((array) ($w['device_ids'] ?? []) as $did) {
                        $failedDevices[(int) $did] = $cat;
                    }
                }
            }
        }

        // Group devices by OS
        $byOs = [];
        foreach ($devices as $dev) {
            $os = strtolower(trim((string) ($dev['os'] ?? '')));
            if ($os === '') {
                continue;
            }
            $byOs[$os][] = $dev;
        }

        $campaigns = [];
        foreach ($byOs as $os => $osDevices) {
            $osPolicies = array_values(array_filter(
                $policies,
                static fn (array $p): bool => strtolower(trim((string) ($p['os'] ?? ''))) === $os
            ));
            if ($osPolicies === []) {
                continue;
            }

            $primaryPol = $osPolicies[0];
            $campaignName = trim((string) ($primaryPol['platform_label'] ?? '')) ?: strtoupper($os);
            $targetRelease = trim(explode(',', (string) ($primaryPol['approved_version'] ?? ''))[0] ?? '');

            $total = count($osDevices);
            $completed = 0;
            $failed = 0;
            $pending = 0;
            $intermediateNeeded = 0;
            $interVersions = [];
            $lowStorageCount = 0;
            $remainingSites = [];
            $failureCats = [];
            $modelPatterns = [];
            $anyChecksumVerified = false;
            $anyRollbackTpl = false;

            foreach ($osPolicies as $p) {
                $mp = trim((string) ($p['model_pattern'] ?? '*'));
                if ($mp !== '') {
                    $modelPatterns[$mp] = true;
                }
                if (! empty($p['checksum_verified'])) {
                    $anyChecksumVerified = true;
                }
                if (! empty($p['upgrade_template_id']) && isset($rollbackReadyByTpl[(int) $p['upgrade_template_id']])) {
                    $anyRollbackTpl = true;
                }
            }

            foreach ($osDevices as $dev) {
                $did = (int) ($dev['device_id'] ?? 0);
                $hw = trim((string) ($dev['hardware'] ?? ''));
                $ver = trim((string) ($dev['version'] ?? ''));
                $loc = trim((string) ($dev['location'] ?? ''));

                $pol = FirmwareComplianceService::matchPolicy($os, $hw, $osPolicies);
                $status = FirmwareComplianceService::classifyVersion($ver, $pol, $os);

                if (isset($dev['min_free_storage_pct']) && is_numeric($dev['min_free_storage_pct']) && (float) $dev['min_free_storage_pct'] < 10.0) {
                    $lowStorageCount++;
                }

                if ($status === FirmwareComplianceService::STATUS_APPROVED) {
                    $completed++;
                    continue;
                }

                if ($loc !== '') {
                    $remainingSites[strtolower($loc)] = $loc;
                }

                // Check if multi-hop intermediate upgrade is needed
                $path = FirmwareComplianceService::buildUpgradePath($ver, $pol, $os);
                if (count($path) === 3) {
                    $intermediateNeeded++;
                    $interVersions[$path[1]] = true;
                }

                if (isset($failedDevices[$did])) {
                    $failed++;
                    $cat = $failedDevices[$did];
                    $failureCats[$cat] = ($failureCats[$cat] ?? 0) + 1;
                } else {
                    $pending++;
                }
            }

            $remaining = $pending + $failed;
            $remWaves = $remaining > 0 ? (int) ceil($remaining / $devsPerWave) : 0;
            $estMins = $remWaves * $minsPerWave;
            $hrs = intdiv($estMins, 60);
            $remM = $estMins % 60;
            $estHuman = $estMins === 0 ? 'Complete' : ($hrs > 0 ? "{$hrs}h {$remM}m" : "{$remM}m");

            $campaigns[] = [
                'campaign' => $campaignName,
                'os' => $os,
                'target_release' => $targetRelease,
                'total' => $total,
                'completed' => $completed,
                'failed' => $failed,
                'pending' => $pending,
                'percent_complete' => $total > 0 ? round(($completed / $total) * 100, 1) : 0.0,
                'hardware_compatibility' => array_keys($modelPatterns),
                'required_intermediate_upgrades' => $intermediateNeeded,
                'intermediate_versions' => array_keys($interVersions),
                'storage_requirements' => [
                    'min_free_pct' => 10.0,
                    'devices_low_storage' => $lowStorageCount,
                    'image_filename' => (string) ($primaryPol['image_filename'] ?? ''),
                    'checksum_verified' => $anyChecksumVerified,
                ],
                'maintenance_windows' => (bool) (function_exists('config') ? config('semaphore.require_maintenance', false) : false)
                    ? 'Mandatory LibreNMS maintenance window'
                    : 'Site calendar / Auto-maintenance optional',
                'failure_categories' => $failureCats,
                'estimated_completion_minutes' => $estMins,
                'estimated_completion_human' => $estHuman,
                'remaining_sites' => count($remainingSites),
                'rollback_readiness' => $anyRollbackTpl ? 'ready' : 'configure_rollback_template',
            ];
        }

        usort($campaigns, static fn (array $a, array $b): int => ($b['total'] <=> $a['total']) ?: strcasecmp($a['campaign'], $b['campaign']));

        return $campaigns;
    }
}
