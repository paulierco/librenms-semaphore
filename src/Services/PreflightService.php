<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

/**
 * Evaluates Pre-flight readiness checks (3.3) before a Semaphore job runs:
 *   - snmp_reachability: LibreNMS SNMP status == up
 *   - ssh_reachability: optional TCP port 22 probe
 *   - available_storage: free storage >= threshold on devices reporting storage
 *   - active_critical_alerts: zero active critical LibreNMS alerts
 *   - maintenance_coverage: targets covered by active maintenance or selected auto-maintenance
 *   - existing_automation_jobs: no currently running/waiting Semaphore task on the same targets
 *
 * Required checks are configurable per template via SEMAPHORE_PREFLIGHT_RULES.
 */
class PreflightService
{
    public const ALL_CHECKS = [
        'snmp_reachability',
        'snmp_freshness',
        'ssh_reachability',
        'available_storage',
        'cpu_memory',
        'power_redundancy',
        'stack_health',
        'backup_freshness',
        'active_critical_alerts',
        'maintenance_coverage',
        'existing_automation_jobs',
    ];

    public const ALIAS_MAP = [
        'snmp' => 'snmp_reachability',
        'snmp_reachability' => 'snmp_reachability',
        'freshness' => 'snmp_freshness',
        'snmp_freshness' => 'snmp_freshness',
        'ssh' => 'ssh_reachability',
        'ssh_reachability' => 'ssh_reachability',
        'storage' => 'available_storage',
        'available_storage' => 'available_storage',
        'cpu' => 'cpu_memory',
        'memory' => 'cpu_memory',
        'cpu_memory' => 'cpu_memory',
        'psu' => 'power_redundancy',
        'power' => 'power_redundancy',
        'power_redundancy' => 'power_redundancy',
        'stack' => 'stack_health',
        'vc' => 'stack_health',
        'stack_health' => 'stack_health',
        'backup' => 'backup_freshness',
        'oxidized' => 'backup_freshness',
        'backup_freshness' => 'backup_freshness',
        'alerts' => 'active_critical_alerts',
        'active_critical_alerts' => 'active_critical_alerts',
        'maintenance' => 'maintenance_coverage',
        'maintenance_coverage' => 'maintenance_coverage',
        'jobs' => 'existing_automation_jobs',
        'existing_automation_jobs' => 'existing_automation_jobs',
    ];

    /**
     * Resolve which pre-flight checks are required (blocking) for a given template ID.
     *
     * Format for SEMAPHORE_PREFLIGHT_RULES:
     *   "2:snmp,ssh,storage,alerts,maintenance,jobs; 1:snmp,jobs"
     *
     * @return list<string>
     */
    public static function requiredChecksForTemplate(int $templateId, bool $isDisruptive, ?string $rawRules = null): array
    {
        $source = trim((string) ($rawRules ?? config('semaphore.preflight_rules', '')));
        if ($source !== '') {
            foreach (explode(';', $source) as $entry) {
                $entry = trim($entry);
                if ($entry === '' || ! str_contains($entry, ':')) {
                    continue;
                }
                [$tplKey, $checksStr] = explode(':', $entry, 2);
                $tplKey = trim($tplKey);
                if ($tplKey === '*' || (ctype_digit($tplKey) && (int) $tplKey === $templateId)) {
                    $resolved = [];
                    foreach (explode(',', $checksStr) as $tok) {
                        $k = strtolower(trim($tok));
                        if (isset(self::ALIAS_MAP[$k])) {
                            $resolved[self::ALIAS_MAP[$k]] = true;
                        }
                    }
                    if ($resolved !== []) {
                        return array_keys($resolved);
                    }
                }
            }
        }

        if ($isDisruptive) {
            $checks = ['snmp_reachability', 'available_storage', 'active_critical_alerts', 'maintenance_coverage', 'existing_automation_jobs'];
            if ((bool) config('semaphore.preflight_ssh', false)) {
                array_splice($checks, 1, 0, ['ssh_reachability']);
            }

            return $checks;
        }

        $checks = ['snmp_reachability', 'existing_automation_jobs'];
        if ((bool) config('semaphore.preflight_ssh', false)) {
            $checks[] = 'ssh_reachability';
        }

        return $checks;
    }

    /**
     * Evaluate all pre-flight checks against captured snapshots and execution context.
     *
     * @param list<array{device_id:int,hostname:string,target:string,ip?:?string,maintenance_state:string}> $targets
     * @param array<int,array<string,mixed>> $snapshots
     * @param list<array<string,mixed>> $runningTasks Currently running/waiting Semaphore tasks
     * @param list<string> $requiredChecks
     * @param ?callable(string):bool $sshProbe Optional TCP port 22 probe callback (for testing/injection)
     * @return array{
     *   ready:bool,
     *   blockerCount:int,
     *   warningCount:int,
     *   targetCount:int,
     *   requiredChecks:list<string>,
     *   checks:list<array{
     *     key:string,
     *     label:string,
     *     passed:int,
     *     total:int,
     *     display:string,
     *     status:string,
     *     blocking:bool,
     *     failedDevices:list<string>
     *   }>
     * }
     */
    public static function evaluate(
        array $targets,
        array $snapshots,
        array $runningTasks,
        array $requiredChecks,
        int $maintenanceMinutes = 0,
        float $minFreeStoragePct = 10.0,
        bool $runSshProbe = false,
        ?callable $sshProbe = null,
    ): array {
        $total = count($targets);
        $reqMap = array_fill_keys($requiredChecks, true);
        $checks = [];
        $blockers = 0;
        $warnings = 0;

        $addCheck = static function (
            string $key,
            string $label,
            int $passed,
            int $totalCount,
            string $display,
            array $failedDevices,
            bool $skipped = false
        ) use (&$checks, &$blockers, &$warnings, $reqMap): void {
            $isRequired = isset($reqMap[$key]);
            if ($skipped) {
                $status = 'skip';
            } elseif ($failedDevices === []) {
                $status = 'pass';
            } elseif ($isRequired) {
                $status = 'fail';
                $blockers++;
            } else {
                $status = 'warn';
                $warnings++;
            }
            $checks[] = [
                'key' => $key,
                'label' => $label,
                'passed' => $passed,
                'total' => $totalCount,
                'display' => $display,
                'status' => $status,
                'blocking' => $isRequired && ! $skipped && $failedDevices !== [],
                'failedDevices' => array_slice($failedDevices, 0, 20),
            ];
        };

        // 1. SNMP reachability
        $snmpFailed = [];
        foreach ($targets as $t) {
            $snap = $snapshots[$t['device_id']] ?? null;
            if (! is_array($snap) || empty($snap['snmp_reachable'])) {
                $snmpFailed[] = $t['hostname'];
            }
        }
        $snmpPass = $total - count($snmpFailed);
        $addCheck('snmp_reachability', 'SNMP reachability', $snmpPass, $total, "{$snmpPass}/{$total}", $snmpFailed);

        // 2. SSH reachability (when enabled or explicitly required; capped at 25 hosts for interactive speed)
        $doSsh = ($runSshProbe || isset($reqMap['ssh_reachability'])) && $total <= 25;
        if ($doSsh) {
            $probe = $sshProbe ?? static fn (string $host): bool => self::probeTcpPort($host, 22, 1.0);
            $sshFailed = [];
            foreach ($targets as $t) {
                $host = trim((string) ($t['ip'] ?? '')) ?: $t['target'];
                if (! $probe($host)) {
                    $sshFailed[] = $t['hostname'];
                }
            }
            $sshPass = $total - count($sshFailed);
            $addCheck('ssh_reachability', 'SSH reachability', $sshPass, $total, "{$sshPass}/{$total}", $sshFailed);
        } else {
            $addCheck('ssh_reachability', 'SSH reachability', $total, $total, $total > 25 ? 'Skipped (>25 hosts)' : 'Optional', [], true);
        }

        // 3. Available storage
        $storageFailed = [];
        $storageChecked = 0;
        foreach ($targets as $t) {
            $snap = $snapshots[$t['device_id']] ?? null;
            if (is_array($snap) && isset($snap['min_free_storage_pct']) && is_numeric($snap['min_free_storage_pct'])) {
                $storageChecked++;
                if ((float) $snap['min_free_storage_pct'] < $minFreeStoragePct) {
                    $storageFailed[] = $t['hostname'].' ('.$snap['min_free_storage_pct'].'% free)';
                }
            }
        }
        if ($storageChecked === 0) {
            $addCheck('available_storage', 'Available storage', $total, $total, 'N/A', [], true);
        } else {
            $storagePass = $storageChecked - count($storageFailed);
            $addCheck('available_storage', 'Available storage', $storagePass, $storageChecked, "{$storagePass}/{$storageChecked}", $storageFailed);
        }

        // 4. Active critical alerts
        $alertFailed = [];
        $alertTotal = 0;
        foreach ($targets as $t) {
            $snap = $snapshots[$t['device_id']] ?? null;
            $cnt = is_array($snap) ? (int) ($snap['critical_alerts'] ?? 0) : 0;
            if ($cnt > 0) {
                $alertTotal += $cnt;
                $alertFailed[] = $t['hostname']." ({$cnt})";
            }
        }
        $alertPass = $total - count($alertFailed);
        $addCheck(
            'active_critical_alerts',
            'Active critical alerts',
            $alertPass,
            $total,
            $alertTotal === 0 ? 'None' : "{$alertTotal} active",
            $alertFailed
        );

        // 5. Maintenance coverage
        $maintFailed = [];
        foreach ($targets as $t) {
            $st = (string) ($t['maintenance_state'] ?? MaintenanceService::STATE_UNKNOWN);
            $covered = ($st === MaintenanceService::STATE_ACTIVE)
                || ($st === MaintenanceService::STATE_INACTIVE && $maintenanceMinutes > 0);
            if (! $covered) {
                $maintFailed[] = $t['hostname'].($st === MaintenanceService::STATE_UNKNOWN ? ' (unknown)' : '');
            }
        }
        $maintPass = $total - count($maintFailed);
        $addCheck('maintenance_coverage', 'Maintenance coverage', $maintPass, $total, "{$maintPass}/{$total}", $maintFailed);

        // 6. Existing running automation jobs targeting any of these hosts
        $activeHostTokens = [];
        foreach ($runningTasks as $rt) {
            $st = strtolower(trim((string) ($rt['status'] ?? '')));
            if (! in_array($st, ['running', 'waiting'], true)) {
                continue;
            }
            $lim = trim((string) ($rt['limit'] ?? ''));
            if ($lim === '') {
                continue;
            }
            foreach (explode(',', $lim) as $tok) {
                $tok = strtolower(trim($tok));
                if ($tok !== '') {
                    $activeHostTokens[$tok] = (int) ($rt['id'] ?? 0);
                }
            }
        }
        $busyFailed = [];
        foreach ($targets as $t) {
            $keys = [strtolower($t['target']), strtolower($t['hostname'])];
            foreach ($keys as $k) {
                if (isset($activeHostTokens[$k])) {
                    $busyFailed[] = $t['hostname'].' (task #'.$activeHostTokens[$k].')';
                    break;
                }
            }
        }
        $busyPass = $total - count($busyFailed);
        $addCheck(
            'existing_automation_jobs',
            'Existing automation jobs',
            $busyPass,
            $total,
            $busyFailed === [] ? 'None' : count($busyFailed).' running',
            $busyFailed
        );

        // 7. SNMP poll freshness (4.4 — detect stale LibreNMS data before acting)
        $maxPollAge = function_exists('config') ? max(1, (int) config('semaphore.preflight_max_poll_age_minutes', 15)) : 15;
        $freshChecked = 0;
        $freshFailed = [];
        foreach ($targets as $t) {
            $snap = $snapshots[$t['device_id']] ?? null;
            if (is_array($snap) && isset($snap['poll_age_minutes']) && is_numeric($snap['poll_age_minutes'])) {
                $freshChecked++;
                if ((float) $snap['poll_age_minutes'] > $maxPollAge) {
                    $freshFailed[] = $t['hostname'].' ('.round((float) $snap['poll_age_minutes'], 1).'m old)';
                }
            }
        }
        if ($freshChecked > 0 || isset($reqMap['snmp_freshness'])) {
            $freshPass = $freshChecked - count($freshFailed);
            $addCheck('snmp_freshness', 'SNMP poll freshness', $freshPass, max(1, $freshChecked), $freshChecked === 0 ? 'Unknown' : "{$freshPass}/{$freshChecked}", $freshChecked === 0 ? ['No poll timestamp'] : $freshFailed);
        }

        // 8. CPU & Memory utilization (4.4)
        $resChecked = 0;
        $resFailed = [];
        foreach ($targets as $t) {
            $snap = $snapshots[$t['device_id']] ?? null;
            if (! is_array($snap)) {
                continue;
            }
            $cpu = isset($snap['cpu_percent']) && is_numeric($snap['cpu_percent']) ? (float) $snap['cpu_percent'] : null;
            $mem = isset($snap['memory_percent']) && is_numeric($snap['memory_percent']) ? (float) $snap['memory_percent'] : null;
            if ($cpu !== null || $mem !== null) {
                $resChecked++;
                if (($cpu !== null && $cpu > 85.0) || ($mem !== null && $mem > 90.0)) {
                    $resFailed[] = $t['hostname'].' (CPU '.($cpu ?? '?').'% / Mem '.($mem ?? '?').'%)';
                }
            }
        }
        if ($resChecked > 0 || isset($reqMap['cpu_memory'])) {
            $resPass = $resChecked - count($resFailed);
            $addCheck('cpu_memory', 'CPU & memory headroom', $resPass, max(1, $resChecked), $resChecked === 0 ? 'N/A' : "{$resPass}/{$resChecked}", $resFailed, $resChecked === 0);
        }

        // 9. Power supply redundancy (4.4)
        $psuChecked = 0;
        $psuFailed = [];
        foreach ($targets as $t) {
            $snap = $snapshots[$t['device_id']] ?? null;
            if (is_array($snap) && ((int) ($snap['psu_total'] ?? 0) > 0 || (int) ($snap['psu_failed'] ?? 0) > 0)) {
                $psuChecked++;
                if ((int) ($snap['psu_failed'] ?? 0) > 0) {
                    $psuFailed[] = $t['hostname'].' ('.$snap['psu_failed'].' failed PSU)';
                }
            }
        }
        if ($psuChecked > 0 || isset($reqMap['power_redundancy'])) {
            $psuPass = $psuChecked - count($psuFailed);
            $addCheck('power_redundancy', 'Power supply redundancy', $psuPass, max(1, $psuChecked), $psuChecked === 0 ? 'N/A' : "{$psuPass}/{$psuChecked}", $psuFailed, $psuChecked === 0);
        }

        // 10. Oxidized configuration backup freshness (4.4 + 4.6)
        $bakChecked = 0;
        $bakFailed = [];
        foreach ($targets as $t) {
            $snap = $snapshots[$t['device_id']] ?? null;
            if (is_array($snap) && array_key_exists('oxidized_fresh', $snap)) {
                $bakChecked++;
                if (empty($snap['oxidized_fresh'])) {
                    $bakFailed[] = $t['hostname'].' ('.($snap['oxidized_status'] ?? 'stale').')';
                }
            }
        }
        if ($bakChecked > 0 || isset($reqMap['backup_freshness'])) {
            $bakPass = $bakChecked - count($bakFailed);
            $addCheck('backup_freshness', 'Config backup freshness (Oxidized)', $bakPass, max(1, $bakChecked), $bakChecked === 0 ? 'Not configured' : "{$bakPass}/{$bakChecked}", $bakChecked === 0 ? ['Oxidized backup status unavailable'] : $bakFailed);
        }

        return [
            'ready' => $blockers === 0,
            'blockerCount' => $blockers,
            'warningCount' => $warnings,
            'targetCount' => $total,
            'requiredChecks' => array_values($requiredChecks),
            'checks' => $checks,
        ];
    }

    private static function probeTcpPort(string $host, int $port, float $timeoutSec): bool
    {
        $clean = trim($host);
        if ($clean === '') {
            return false;
        }
        $target = str_contains($clean, ':') ? "[{$clean}]:{$port}" : "{$clean}:{$port}";
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client("tcp://{$target}", $errno, $errstr, $timeoutSec);
        if (is_resource($sock)) {
            fclose($sock);

            return true;
        }

        return false;
    }
}
