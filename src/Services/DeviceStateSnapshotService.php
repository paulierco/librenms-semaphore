<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Captures point-in-time LibreNMS device health snapshots (SNMP reachability,
 * firmware version, up interfaces, LLDP/CDP neighbors, LACP members, CPU %,
 * active critical alerts, and available storage) and computes before/after
 * post-flight validation diffs.
 */
class DeviceStateSnapshotService
{
    /**
     * Capture health snapshots for a list of LibreNMS Device models (or objects).
     * Uses batched aggregate queries (zero N+1 queries) and degrades gracefully
     * if any optional LibreNMS table is unavailable.
     *
     * @param iterable<object> $devices
     * @return array<int,array<string,mixed>> Keyed by device_id
     */
    public function captureForDevices(iterable $devices): array
    {
        $byId = [];
        $ids = [];
        foreach ($devices as $dev) {
            $id = (int) ($dev->device_id ?? 0);
            if ($id <= 0) {
                continue;
            }
            $ids[] = $id;
            $byId[$id] = [
                'device_id' => $id,
                'hostname' => (string) ($dev->hostname ?? "device-{$id}"),
                'os' => trim((string) ($dev->os ?? '')),
                'snmp_reachable' => ((int) ($dev->status ?? 0) === 1) && empty($dev->disabled),
                'firmware' => trim((string) ($dev->version ?? '')),
                'active_interfaces' => 0,
                'lldp_neighbors' => 0,
                'lacp_members' => 0,
                'cpu_percent' => null,
                'critical_alerts' => 0,
                'min_free_storage_pct' => null,
                'captured_at' => gmdate('c'),
            ];
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }

        if (! class_exists(DB::class) || ! class_exists(Schema::class)) {
            return $byId;
        }

        // Active up interfaces per device
        try {
            if (Schema::hasTable('ports')) {
                $rows = DB::table('ports')
                    ->selectRaw('device_id, COUNT(*) AS cnt')
                    ->whereIn('device_id', $ids)
                    ->where('ifOperStatus', 'up')
                    ->where('deleted', 0)
                    ->where('disabled', 0)
                    ->groupBy('device_id')
                    ->get();
                foreach ($rows as $r) {
                    $did = (int) $r->device_id;
                    if (isset($byId[$did])) {
                        $byId[$did]['active_interfaces'] = (int) $r->cnt;
                    }
                }
            }
        } catch (\Throwable) {
            // Keep default 0 if query fails.
        }

        // Active LLDP/CDP neighbors per device
        try {
            if (Schema::hasTable('links')) {
                $rows = DB::table('links')
                    ->selectRaw('local_device_id AS device_id, COUNT(*) AS cnt')
                    ->whereIn('local_device_id', $ids)
                    ->where('active', 1)
                    ->groupBy('local_device_id')
                    ->get();
                foreach ($rows as $r) {
                    $did = (int) $r->device_id;
                    if (isset($byId[$did])) {
                        $byId[$did]['lldp_neighbors'] = (int) $r->cnt;
                    }
                }
            }
        } catch (\Throwable) {
        }

        // Active LACP / LAG member ports per device
        try {
            if (Schema::hasTable('ports_stack') && Schema::hasTable('ports')) {
                $rows = DB::table('ports_stack AS ps')
                    ->join('ports AS hp', 'hp.port_id', '=', 'ps.high_port_id')
                    ->join('ports AS lp', 'lp.port_id', '=', 'ps.low_port_id')
                    ->selectRaw('ps.device_id, COUNT(DISTINCT ps.low_port_id) AS cnt')
                    ->whereIn('ps.device_id', $ids)
                    ->where('ps.ifStackStatus', 'active')
                    ->where('hp.ifType', 'ieee8023adLag')
                    ->where('lp.ifOperStatus', 'up')
                    ->where('lp.deleted', 0)
                    ->groupBy('ps.device_id')
                    ->get();
                foreach ($rows as $r) {
                    $did = (int) $r->device_id;
                    if (isset($byId[$did])) {
                        $byId[$did]['lacp_members'] = (int) $r->cnt;
                    }
                }
            }
        } catch (\Throwable) {
        }

        // Average CPU utilization per device
        try {
            if (Schema::hasTable('processors')) {
                $rows = DB::table('processors')
                    ->selectRaw('device_id, AVG(processor_usage) AS avg_cpu')
                    ->whereIn('device_id', $ids)
                    ->groupBy('device_id')
                    ->get();
                foreach ($rows as $r) {
                    $did = (int) $r->device_id;
                    if (isset($byId[$did]) && $r->avg_cpu !== null) {
                        $byId[$did]['cpu_percent'] = round((float) $r->avg_cpu, 1);
                    }
                }
            }
        } catch (\Throwable) {
        }

        // Active critical alerts per device
        try {
            if (Schema::hasTable('alerts') && Schema::hasTable('alert_rules')) {
                $rows = DB::table('alerts AS a')
                    ->join('alert_rules AS ar', 'ar.id', '=', 'a.rule_id')
                    ->selectRaw('a.device_id, COUNT(*) AS cnt')
                    ->whereIn('a.device_id', $ids)
                    ->where('a.state', 1)
                    ->where('ar.severity', 'critical')
                    ->groupBy('a.device_id')
                    ->get();
                foreach ($rows as $r) {
                    $did = (int) $r->device_id;
                    if (isset($byId[$did])) {
                        $byId[$did]['critical_alerts'] = (int) $r->cnt;
                    }
                }
            }
        } catch (\Throwable) {
        }

        // Minimum free storage percentage per device
        try {
            if (Schema::hasTable('storage')) {
                $rows = DB::table('storage')
                    ->selectRaw('device_id, MAX(storage_perc) AS max_used_perc')
                    ->whereIn('device_id', $ids)
                    ->where('storage_size', '>', 0)
                    ->groupBy('device_id')
                    ->get();
                foreach ($rows as $r) {
                    $did = (int) $r->device_id;
                    if (isset($byId[$did]) && $r->max_used_perc !== null) {
                        $byId[$did]['min_free_storage_pct'] = round(max(0.0, 100.0 - (float) $r->max_used_perc), 1);
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $byId;
    }

    /**
     * Compare before and after snapshots across one or more devices and produce
     * per-metric Pass / Fail / Info verdicts for post-flight validation (3.4).
     *
     * @param array<int|string,array<string,mixed>> $beforeByDevice
     * @param array<int|string,array<string,mixed>> $afterByDevice
     * @param array{maxCpuPercent?:float,maxCpuDelta?:float} $thresholds
     * @return array{
     *   passed:bool,
     *   failedChecks:int,
     *   totalChecks:int,
     *   validatedAt:string,
     *   devices:list<array{
     *     device_id:int,
     *     hostname:string,
     *     passed:bool,
     *     failedChecks:int,
     *     metrics:list<array{key:string,label:string,before:string,after:string,status:string}>
     *   }>
     * }
     */
    public static function compareSnapshots(array $beforeByDevice, array $afterByDevice, array $thresholds = []): array
    {
        $maxCpu = (float) ($thresholds['maxCpuPercent'] ?? 85.0);
        $maxCpuDelta = (float) ($thresholds['maxCpuDelta'] ?? 25.0);

        $deviceResults = [];
        $totalChecks = 0;
        $totalFailed = 0;

        $allIds = array_values(array_unique(array_merge(
            array_map('intval', array_keys($beforeByDevice)),
            array_map('intval', array_keys($afterByDevice))
        )));

        foreach ($allIds as $id) {
            $before = $beforeByDevice[$id] ?? $beforeByDevice[(string) $id] ?? null;
            $after = $afterByDevice[$id] ?? $afterByDevice[(string) $id] ?? null;
            if (! is_array($before) || ! is_array($after)) {
                continue;
            }

            $metrics = [];

            // 1. SNMP reachable
            $bSnmp = ! empty($before['snmp_reachable']);
            $aSnmp = ! empty($after['snmp_reachable']);
            $metrics[] = [
                'key' => 'snmp_reachable',
                'label' => 'SNMP reachable',
                'before' => $bSnmp ? 'Yes' : 'No',
                'after' => $aSnmp ? 'Yes' : 'No',
                'status' => $aSnmp ? 'pass' : 'fail',
            ];

            // 2. Firmware version
            $bFw = trim((string) ($before['firmware'] ?? '')) ?: '—';
            $aFw = trim((string) ($after['firmware'] ?? '')) ?: '—';
            $metrics[] = [
                'key' => 'firmware',
                'label' => 'Firmware',
                'before' => $bFw,
                'after' => $aFw,
                'status' => ($aFw !== '—') ? 'pass' : 'info',
            ];

            // 3. Active interfaces
            $bIf = (int) ($before['active_interfaces'] ?? 0);
            $aIf = (int) ($after['active_interfaces'] ?? 0);
            $metrics[] = [
                'key' => 'active_interfaces',
                'label' => 'Active interfaces',
                'before' => (string) $bIf,
                'after' => (string) $aIf,
                'status' => $aIf >= $bIf ? 'pass' : 'fail',
            ];

            // 4. LLDP neighbors
            $bLldp = (int) ($before['lldp_neighbors'] ?? 0);
            $aLldp = (int) ($after['lldp_neighbors'] ?? 0);
            $metrics[] = [
                'key' => 'lldp_neighbors',
                'label' => 'LLDP neighbors',
                'before' => (string) $bLldp,
                'after' => (string) $aLldp,
                'status' => $aLldp >= $bLldp ? 'pass' : 'fail',
            ];

            // 5. LACP members (only mark fail if LAG members decreased)
            $bLacp = (int) ($before['lacp_members'] ?? 0);
            $aLacp = (int) ($after['lacp_members'] ?? 0);
            if ($bLacp > 0 || $aLacp > 0) {
                $metrics[] = [
                    'key' => 'lacp_members',
                    'label' => 'LACP members',
                    'before' => (string) $bLacp,
                    'after' => (string) $aLacp,
                    'status' => $aLacp >= $bLacp ? 'pass' : 'fail',
                ];
            }

            // 6. CPU utilization
            $bCpu = isset($before['cpu_percent']) && is_numeric($before['cpu_percent']) ? (float) $before['cpu_percent'] : null;
            $aCpu = isset($after['cpu_percent']) && is_numeric($after['cpu_percent']) ? (float) $after['cpu_percent'] : null;
            if ($bCpu !== null || $aCpu !== null) {
                $cpuOk = $aCpu === null || ($aCpu <= $maxCpu && ($bCpu === null || ($aCpu - $bCpu) <= $maxCpuDelta));
                $metrics[] = [
                    'key' => 'cpu_percent',
                    'label' => 'CPU utilization',
                    'before' => $bCpu !== null ? round($bCpu, 1).'%' : '—',
                    'after' => $aCpu !== null ? round($aCpu, 1).'%' : '—',
                    'status' => $cpuOk ? 'pass' : 'fail',
                ];
            }

            // 7. Active critical alerts
            $bAlerts = (int) ($before['critical_alerts'] ?? 0);
            $aAlerts = (int) ($after['critical_alerts'] ?? 0);
            $metrics[] = [
                'key' => 'critical_alerts',
                'label' => 'Critical alerts',
                'before' => (string) $bAlerts,
                'after' => (string) $aAlerts,
                'status' => $aAlerts <= $bAlerts ? 'pass' : 'fail',
            ];

            $devFailed = 0;
            foreach ($metrics as $m) {
                $totalChecks++;
                if ($m['status'] === 'fail') {
                    $devFailed++;
                    $totalFailed++;
                }
            }

            $deviceResults[] = [
                'device_id' => $id,
                'hostname' => (string) ($after['hostname'] ?? $before['hostname'] ?? "device-{$id}"),
                'passed' => $devFailed === 0,
                'failedChecks' => $devFailed,
                'metrics' => $metrics,
            ];
        }

        return [
            'passed' => $totalFailed === 0,
            'failedChecks' => $totalFailed,
            'totalChecks' => $totalChecks,
            'validatedAt' => gmdate('c'),
            'devices' => $deviceResults,
        ];
    }
}
