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
    public const OUTCOME_EXECUTION_SUCCESSFUL = 'execution_successful';
    public const OUTCOME_VALIDATION_PENDING = 'validation_pending';
    public const OUTCOME_VALIDATION_SUCCESSFUL = 'validation_successful';
    public const OUTCOME_VALIDATION_WARNINGS = 'validation_warnings';
    public const OUTCOME_VALIDATION_FAILED = 'validation_failed';
    public const OUTCOME_VALIDATION_INCONCLUSIVE = 'validation_inconclusive';
    public const OUTCOME_MANUAL_INVESTIGATION = 'manual_investigation_required';

    /** Maximum up-interface names recorded per device in a snapshot. */
    public const MAX_UP_INTERFACES_SNAPSHOT = 500;

    /** Maximum port names listed in a before/after ports_down or ports_up diff. */
    public const MAX_PORT_DIFF_LIST = 50;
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
            $lastPolled = isset($dev->last_polled) && trim((string) $dev->last_polled) !== ''
                ? trim((string) $dev->last_polled)
                : null;
            $lastPing = isset($dev->last_ping) && trim((string) $dev->last_ping) !== ''
                ? trim((string) $dev->last_ping)
                : null;
            $pollAgeMins = null;
            if ($lastPolled !== null && ($ts = strtotime($lastPolled)) !== false) {
                $pollAgeMins = round(max(0.0, (time() - $ts) / 60.0), 1);
            }
            $byId[$id] = [
                'device_id' => $id,
                'hostname' => (string) ($dev->hostname ?? "device-{$id}"),
                'os' => trim((string) ($dev->os ?? '')),
                'snmp_reachable' => ((int) ($dev->status ?? 0) === 1) && empty($dev->disabled),
                'last_polled' => $lastPolled,
                'last_ping' => $lastPing,
                'poll_age_minutes' => $pollAgeMins,
                'firmware' => trim((string) ($dev->version ?? '')),
                'active_interfaces' => 0,
                'up_interfaces' => [],
                'lldp_neighbors' => 0,
                'lacp_members' => 0,
                'lacp_down' => 0,
                'cpu_percent' => null,
                'memory_percent' => null,
                'psu_total' => 0,
                'psu_failed' => 0,
                'stack_members' => 0,
                'port_errors' => null,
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

        // Active up interfaces & cumulative port errors per device
        try {
            if (Schema::hasTable('ports')) {
                $hasErrCols = Schema::hasColumn('ports', 'ifInErrors') && Schema::hasColumn('ports', 'ifOutErrors');
                $selectExpr = $hasErrCols
                    ? 'device_id, COUNT(*) AS cnt, SUM(COALESCE(ifInErrors, 0) + COALESCE(ifOutErrors, 0)) AS err_sum'
                    : 'device_id, COUNT(*) AS cnt';
                $rows = DB::table('ports')
                    ->selectRaw($selectExpr)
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
                        if ($hasErrCols && isset($r->err_sum)) {
                            $byId[$did]['port_errors'] = (int) $r->err_sum;
                        }
                    }
                }

                // Batched list of up interface names per device (zero N+1 queries)
                $nameCol = Schema::hasColumn('ports', 'ifName')
                    ? 'ifName'
                    : (Schema::hasColumn('ports', 'ifDescr') ? 'ifDescr' : null);
                if ($nameCol !== null) {
                    $portRows = DB::table('ports')
                        ->select(['device_id', DB::raw("{$nameCol} AS if_name")])
                        ->whereIn('device_id', $ids)
                        ->where('ifOperStatus', 'up')
                        ->where('deleted', 0)
                        ->where('disabled', 0)
                        ->get();
                    $grouped = [];
                    foreach ($portRows as $pr) {
                        $did = (int) ($pr->device_id ?? 0);
                        $name = trim((string) ($pr->if_name ?? ''));
                        if ($did > 0 && $name !== '' && isset($byId[$did])) {
                            $grouped[$did][$name] = true;
                        }
                    }
                    foreach ($grouped as $did => $nameSet) {
                        $names = array_keys($nameSet);
                        usort($names, 'strnatcasecmp');
                        $byId[$did]['up_interfaces'] = array_slice($names, 0, self::MAX_UP_INTERFACES_SNAPSHOT);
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

        // Active & down LACP / LAG member ports per device (single batched query)
        try {
            if (Schema::hasTable('ports_stack') && Schema::hasTable('ports')) {
                $hasAdminCol = Schema::hasColumn('ports', 'ifAdminStatus');
                $downCond = $hasAdminCol
                    ? "lp.ifOperStatus <> 'up' AND lp.disabled = 0 AND (lp.ifAdminStatus IS NULL OR lp.ifAdminStatus = 'up')"
                    : "lp.ifOperStatus <> 'up' AND lp.disabled = 0";
                $rows = DB::table('ports_stack AS ps')
                    ->join('ports AS hp', 'hp.port_id', '=', 'ps.high_port_id')
                    ->join('ports AS lp', 'lp.port_id', '=', 'ps.low_port_id')
                    ->selectRaw(
                        "ps.device_id,
                         COUNT(DISTINCT CASE WHEN lp.ifOperStatus = 'up' THEN ps.low_port_id END) AS up_cnt,
                         COUNT(DISTINCT CASE WHEN {$downCond} THEN ps.low_port_id END) AS down_cnt"
                    )
                    ->whereIn('ps.device_id', $ids)
                    ->where('ps.ifStackStatus', 'active')
                    ->where('hp.ifType', 'ieee8023adLag')
                    ->where('lp.deleted', 0)
                    ->groupBy('ps.device_id')
                    ->get();
                foreach ($rows as $r) {
                    $did = (int) $r->device_id;
                    if (isset($byId[$did])) {
                        $byId[$did]['lacp_members'] = (int) ($r->up_cnt ?? 0);
                        $byId[$did]['lacp_down'] = (int) ($r->down_cnt ?? 0);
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

        // Average memory utilization per device (4.4)
        try {
            if (Schema::hasTable('mempools')) {
                $rows = DB::table('mempools')
                    ->selectRaw('device_id, AVG(mempool_perc) AS avg_mem')
                    ->whereIn('device_id', $ids)
                    ->groupBy('device_id')
                    ->get();
                foreach ($rows as $r) {
                    $did = (int) $r->device_id;
                    if (isset($byId[$did]) && $r->avg_mem !== null) {
                        $byId[$did]['memory_percent'] = round((float) $r->avg_mem, 1);
                    }
                }
            }
        } catch (\Throwable) {
        }

        // Power supply redundancy & failed PSU sensors (4.4)
        try {
            if (Schema::hasTable('sensors')) {
                $rows = DB::table('sensors')
                    ->selectRaw('device_id, COUNT(*) AS total_psu, SUM(CASE WHEN sensor_alert = 1 THEN 1 ELSE 0 END) AS failed_psu')
                    ->whereIn('device_id', $ids)
                    ->where('sensor_class', 'state')
                    ->where(static function ($q): void {
                        $q->where('sensor_descr', 'like', '%power%')
                            ->orWhere('sensor_descr', 'like', '%psu%');
                    })
                    ->groupBy('device_id')
                    ->get();
                foreach ($rows as $r) {
                    $did = (int) $r->device_id;
                    if (isset($byId[$did])) {
                        $byId[$did]['psu_total'] = (int) $r->total_psu;
                        $byId[$did]['psu_failed'] = (int) $r->failed_psu;
                    }
                }
            }
        } catch (\Throwable) {
        }

        // Stack / Virtual Chassis member count (Cisco stack / Alcatel-Lucent VC — 4.4)
        try {
            if (Schema::hasTable('entPhysical')) {
                $rows = DB::table('entPhysical')
                    ->selectRaw('device_id, COUNT(*) AS cnt')
                    ->whereIn('device_id', $ids)
                    ->whereIn('entPhysicalClass', ['stack', 'chassis'])
                    ->groupBy('device_id')
                    ->get();
                foreach ($rows as $r) {
                    $did = (int) $r->device_id;
                    if (isset($byId[$did])) {
                        $byId[$did]['stack_members'] = (int) $r->cnt;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $byId;
    }

    /**
     * Evaluate LibreNMS reachability and poll freshness across all expected target devices
     * relative to `$finishedAtTs`:
     *   - A device with `status = 0` (or `disabled = 1` or missing) is classified as
     *     `unreachableHostnames` (and `downConfirmedHostnames` when `last_ping > finishedAtTs`).
     *     It is never considered freshly polled; while waiting it stays pending (may be
     *     rebooting), and at timeout it fails validation as unreachable after change.
     *   - A device that is up (`status = 1 && !disabled`) whose `last_polled` is missing
     *     or `<= finishedAtTs` is classified as `staleHostnames` (pending while waiting,
     *     inconclusive at timeout).
     *   - `allFresh` is true only when every target device is up AND freshly polled.
     *
     * @param list<int> $expectedDeviceIds
     * @param iterable<object> $devices
     * @return array{
     *   allFresh:bool,
     *   staleHostnames:list<string>,
     *   unreachableHostnames:list<string>,
     *   downConfirmedHostnames:list<string>
     * }
     */
    public static function checkDevicesFreshlyPolled(array $expectedDeviceIds, iterable $devices, int $finishedAtTs): array
    {
        $byId = [];
        foreach ($devices as $dev) {
            $id = (int) ($dev->device_id ?? 0);
            if ($id > 0) {
                $byId[$id] = $dev;
            }
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $expectedDeviceIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [
                'allFresh' => false,
                'staleHostnames' => [],
                'unreachableHostnames' => [],
                'downConfirmedHostnames' => [],
            ];
        }

        $stale = [];
        $unreachable = [];
        $downConfirmed = [];

        foreach ($cleanIds as $id) {
            if (! isset($byId[$id])) {
                $unreachable[] = "device-{$id}";
                continue;
            }
            $dev = $byId[$id];
            $hostname = trim((string) ($dev->hostname ?? '')) ?: "device-{$id}";
            $isUp = ((int) ($dev->status ?? 0) === 1) && empty($dev->disabled);

            if (! $isUp) {
                $unreachable[] = $hostname;
                $rawPing = isset($dev->last_ping) ? trim((string) $dev->last_ping) : '';
                $pingTs = $rawPing !== '' ? strtotime($rawPing) : false;
                if ($pingTs !== false && $pingTs > $finishedAtTs) {
                    $downConfirmed[] = $hostname;
                }
                continue;
            }

            $rawPoll = isset($dev->last_polled) ? trim((string) $dev->last_polled) : '';
            $pollTs = $rawPoll !== '' ? strtotime($rawPoll) : false;
            if ($pollTs === false || $pollTs <= $finishedAtTs) {
                $stale[] = $hostname;
            }
        }

        return [
            'allFresh' => $unreachable === [] && $stale === [],
            'staleHostnames' => $stale,
            'unreachableHostnames' => $unreachable,
            'downConfirmedHostnames' => $downConfirmed,
        ];
    }

    /**
     * Map a persisted `validation_state` string to a compact UI badge descriptor,
     * or null when no validation has been scheduled/run.
     *
     * @return ?array{key:string,label:string,badgeClass:string}
     */
    public static function validationBadge(?string $validationState): ?array
    {
        $st = strtolower(trim((string) $validationState));

        return match ($st) {
            self::OUTCOME_VALIDATION_SUCCESSFUL, 'passed' => [
                'key' => 'passed',
                'label' => 'passed',
                'badgeClass' => 'sem-badge-ok',
            ],
            self::OUTCOME_VALIDATION_WARNINGS, 'warnings' => [
                'key' => 'warnings',
                'label' => 'warnings',
                'badgeClass' => 'sem-badge-warn',
            ],
            self::OUTCOME_VALIDATION_FAILED, 'failed', self::OUTCOME_MANUAL_INVESTIGATION => [
                'key' => 'failed',
                'label' => 'failed',
                'badgeClass' => 'sem-badge-err',
            ],
            self::OUTCOME_VALIDATION_PENDING, 'pending' => [
                'key' => 'pending',
                'label' => 'pending',
                'badgeClass' => 'sem-badge-run',
            ],
            self::OUTCOME_VALIDATION_INCONCLUSIVE, 'inconclusive' => [
                'key' => 'inconclusive',
                'label' => 'inconclusive',
                'badgeClass' => 'sem-badge-muted',
            ],
            default => null,
        };
    }

    /**
     * Compare before and after snapshots across one or more devices and produce
     * per-metric Pass / Warn / Fail / Info verdicts and compact Change impact summaries.
     *
     * @param array<int|string,array<string,mixed>> $beforeByDevice
     * @param array<int|string,array<string,mixed>> $afterByDevice
     * @param array{
     *   maxCpuPercent?:float,
     *   maxCpuDelta?:float,
     *   maxMemoryPercent?:float,
     *   maxPortErrorDelta?:int,
     *   expectedFirmware?:string,
     *   finishedAt?:int|string|null
     * } $thresholds
     * @return array<string,mixed>
     */
    public static function compareSnapshots(array $beforeByDevice, array $afterByDevice, array $thresholds = []): array
    {
        $maxCpu = (float) ($thresholds['maxCpuPercent'] ?? 85.0);
        $maxCpuDelta = (float) ($thresholds['maxCpuDelta'] ?? 25.0);
        $maxMem = (float) ($thresholds['maxMemoryPercent'] ?? 90.0);
        $maxErrorDelta = (int) ($thresholds['maxPortErrorDelta'] ?? 50);
        $expectedFirmware = trim((string) ($thresholds['expectedFirmware'] ?? ''));
        $finishedTs = null;
        if (isset($thresholds['finishedAt']) && $thresholds['finishedAt'] !== '') {
            if (is_int($thresholds['finishedAt'])) {
                $finishedTs = $thresholds['finishedAt'] > 0 ? $thresholds['finishedAt'] : null;
            } elseif (is_string($thresholds['finishedAt'])) {
                $parsedEnd = strtotime(trim($thresholds['finishedAt']));
                $finishedTs = ($parsedEnd !== false && $parsedEnd > 0) ? $parsedEnd : null;
            }
        }

        $deviceResults = [];
        $totalChecks = 0;
        $totalFailed = 0;
        $totalWarnings = 0;
        $hasStalePoll = false;
        $hasNonStaleFailure = false;

        $allIds = array_values(array_unique(array_merge(
            array_map('intval', array_keys($beforeByDevice)),
            array_map('intval', array_keys($afterByDevice))
        )));

        foreach ($allIds as $id) {
            $before = $beforeByDevice[$id] ?? $beforeByDevice[(string) $id] ?? null;
            $after = $afterByDevice[$id] ?? $afterByDevice[(string) $id] ?? null;
            if (! is_array($before)) {
                continue;
            }
            if (! is_array($after)) {
                // Device disappeared from after-snapshot -> fail closed (#15).
                $totalChecks++;
                $totalFailed++;
                $hasNonStaleFailure = true;
                $deviceResults[] = [
                    'device_id' => $id,
                    'hostname' => (string) ($before['hostname'] ?? "device-{$id}"),
                    'passed' => false,
                    'verdict' => 'failed',
                    'failedChecks' => 1,
                    'warningChecks' => 0,
                    'ports_down' => [],
                    'ports_down_total' => 0,
                    'ports_up' => [],
                    'ports_up_total' => 0,
                    'summary' => [
                        'snmp_reachable' => false,
                        'firmware_before' => trim((string) ($before['firmware'] ?? '')) ?: '—',
                        'firmware_after' => '—',
                        'firmware_changed' => false,
                        'ports_up_before' => (int) ($before['active_interfaces'] ?? 0),
                        'ports_up_after' => 0,
                        'ports_down' => [],
                        'ports_down_total' => 0,
                        'critical_alerts_before' => (int) ($before['critical_alerts'] ?? 0),
                        'critical_alerts_after' => 0,
                        'critical_alerts_new' => 0,
                        'lldp_before' => (int) ($before['lldp_neighbors'] ?? 0),
                        'lldp_after' => 0,
                        'lldp_lost' => (int) ($before['lldp_neighbors'] ?? 0),
                        'lacp_before' => (int) ($before['lacp_members'] ?? 0),
                        'lacp_after' => 0,
                        'lacp_down_before' => (int) ($before['lacp_down'] ?? 0),
                        'lacp_down_after' => 0,
                        'psu_total_before' => (int) ($before['psu_total'] ?? 0),
                        'psu_total_after' => 0,
                        'psu_failed_before' => (int) ($before['psu_failed'] ?? 0),
                        'psu_failed_after' => 0,
                        'stack_before' => (int) ($before['stack_members'] ?? 0),
                        'stack_after' => 0,
                        'last_polled' => null,
                    ],
                    'metrics' => [[
                        'key' => 'after_snapshot',
                        'label' => 'Post-flight snapshot',
                        'before' => 'Captured',
                        'after' => 'Missing',
                        'status' => 'fail',
                    ]],
                ];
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

            // 1b. Fresh LibreNMS poll guard (4.5): prefer comparison against task finishedAt when available
            $bPoll = trim((string) ($before['last_polled'] ?? ''));
            $aPoll = trim((string) ($after['last_polled'] ?? ''));
            if ($finishedTs !== null) {
                $aTs = $aPoll !== '' ? strtotime($aPoll) : false;
                $isFresh = ($aTs !== false && $aTs > $finishedTs);
                $metrics[] = [
                    'key' => 'fresh_poll',
                    'label' => 'Fresh LibreNMS poll',
                    'before' => $bPoll !== '' ? $bPoll : '—',
                    'after' => $aPoll !== '' ? $aPoll : 'Not polled',
                    'status' => $isFresh ? 'pass' : 'fail',
                ];
            } elseif ($bPoll !== '' && $aPoll !== '') {
                $bTs = strtotime($bPoll);
                $aTs = strtotime($aPoll);
                $isFresh = ($bTs !== false && $aTs !== false) ? ($aTs > $bTs) : ($aPoll !== $bPoll);
                $metrics[] = [
                    'key' => 'fresh_poll',
                    'label' => 'Fresh LibreNMS poll',
                    'before' => $bPoll,
                    'after' => $aPoll,
                    'status' => $isFresh ? 'pass' : 'fail',
                ];
            }

            // 2. Firmware version (with optional expected-firmware verification — 4.5)
            $bFw = trim((string) ($before['firmware'] ?? '')) ?: '—';
            $aFw = trim((string) ($after['firmware'] ?? '')) ?: '—';
            $fwStatus = ($aFw !== '—') ? 'pass' : 'info';
            if ($expectedFirmware !== '') {
                $fwStatus = ($aFw !== '—' && strcasecmp($aFw, $expectedFirmware) === 0) ? 'pass' : 'fail';
            }
            $metrics[] = [
                'key' => 'firmware',
                'label' => $expectedFirmware !== '' ? "Firmware (expected {$expectedFirmware})" : 'Firmware',
                'before' => $bFw,
                'after' => $aFw,
                'status' => $fwStatus,
            ];

            // 3. Active interfaces + port-level diff (which up ports went down)
            $bIf = (int) ($before['active_interfaces'] ?? 0);
            $aIf = (int) ($after['active_interfaces'] ?? 0);
            $portsDownAll = [];
            $portsUpAll = [];
            if (is_array($before['up_interfaces'] ?? null) && is_array($after['up_interfaces'] ?? null)) {
                $bUp = array_values(array_unique(array_filter(array_map(
                    static fn (mixed $p): string => trim((string) $p),
                    $before['up_interfaces']
                ), static fn (string $p): bool => $p !== '')));
                $aUp = array_values(array_unique(array_filter(array_map(
                    static fn (mixed $p): string => trim((string) $p),
                    $after['up_interfaces']
                ), static fn (string $p): bool => $p !== '')));
                $portsDownAll = array_values(array_diff($bUp, $aUp));
                $portsUpAll = array_values(array_diff($aUp, $bUp));
                usort($portsDownAll, 'strnatcasecmp');
                usort($portsUpAll, 'strnatcasecmp');
            }
            $portsDown = array_slice($portsDownAll, 0, self::MAX_PORT_DIFF_LIST);
            $portsUp = array_slice($portsUpAll, 0, self::MAX_PORT_DIFF_LIST);

            $ifStatus = $aIf < $bIf ? 'fail' : ($portsDownAll !== [] ? 'warn' : 'pass');
            $ifMetric = [
                'key' => 'active_interfaces',
                'label' => 'Active interfaces',
                'before' => (string) $bIf,
                'after' => (string) $aIf,
                'status' => $ifStatus,
            ];
            if ($portsDown !== []) {
                $extraCount = count($portsDownAll) - count($portsDown);
                $ifMetric['detail'] = 'Ports down after change: '.implode(', ', $portsDown)
                    .($extraCount > 0 ? " (+{$extraCount} more)" : '');
            }
            $metrics[] = $ifMetric;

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

            // 5. LACP members (up & down)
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

            $bLacpDown = (int) ($before['lacp_down'] ?? 0);
            $aLacpDown = (int) ($after['lacp_down'] ?? 0);
            if ($bLacpDown > 0 || $aLacpDown > 0) {
                $lacpDownStatus = $aLacpDown > $bLacpDown
                    ? 'fail'
                    : ($aLacpDown > 0 ? 'warn' : 'pass');
                $metrics[] = [
                    'key' => 'lacp_down',
                    'label' => 'LACP members down',
                    'before' => (string) $bLacpDown,
                    'after' => (string) $aLacpDown,
                    'status' => $lacpDownStatus,
                ];
            }

            // 5b. Power supplies (PSU failed / total)
            $bPsuTotal = (int) ($before['psu_total'] ?? 0);
            $aPsuTotal = (int) ($after['psu_total'] ?? 0);
            $bPsuFailed = (int) ($before['psu_failed'] ?? 0);
            $aPsuFailed = (int) ($after['psu_failed'] ?? 0);
            if ($bPsuTotal > 0 || $aPsuTotal > 0 || $bPsuFailed > 0 || $aPsuFailed > 0) {
                $psuStatus = ($aPsuFailed > $bPsuFailed || ($bPsuTotal > 0 && $aPsuTotal < $bPsuTotal))
                    ? 'fail'
                    : ($aPsuFailed > 0 ? 'warn' : 'pass');
                $bPsuText = $bPsuFailed > 0
                    ? "{$bPsuFailed} failed / {$bPsuTotal}"
                    : "{$bPsuTotal} OK";
                $aPsuText = $aPsuFailed > 0
                    ? "{$aPsuFailed} failed / {$aPsuTotal}"
                    : "{$aPsuTotal} OK";
                $metrics[] = [
                    'key' => 'psu_failed',
                    'label' => 'Power supplies',
                    'before' => $bPsuText,
                    'after' => $aPsuText,
                    'status' => $psuStatus,
                ];
            }

            // 6. CPU utilization
            $bCpu = isset($before['cpu_percent']) && is_numeric($before['cpu_percent']) ? (float) $before['cpu_percent'] : null;
            $aCpu = isset($after['cpu_percent']) && is_numeric($after['cpu_percent']) ? (float) $after['cpu_percent'] : null;
            if ($bCpu !== null || $aCpu !== null) {
                $cpuOk = $aCpu === null || ($aCpu <= $maxCpu && ($bCpu === null || ($aCpu - $bCpu) <= $maxCpuDelta));
                $cpuWarnThreshold = max(0.0, $maxCpu - 15.0);
                $cpuStatus = ! $cpuOk
                    ? 'fail'
                    : (($aCpu !== null && $aCpu >= $cpuWarnThreshold) ? 'warn' : 'pass');
                $metrics[] = [
                    'key' => 'cpu_percent',
                    'label' => 'CPU utilization',
                    'before' => $bCpu !== null ? round($bCpu, 1).'%' : '—',
                    'after' => $aCpu !== null ? round($aCpu, 1).'%' : '—',
                    'status' => $cpuStatus,
                ];
            }

            // 6b. Memory utilization (4.5)
            $bMem = isset($before['memory_percent']) && is_numeric($before['memory_percent']) ? (float) $before['memory_percent'] : null;
            $aMem = isset($after['memory_percent']) && is_numeric($after['memory_percent']) ? (float) $after['memory_percent'] : null;
            if ($bMem !== null || $aMem !== null) {
                $memWarnThreshold = max(0.0, $maxMem - 10.0);
                $memStatus = ($aMem !== null && $aMem > $maxMem)
                    ? 'fail'
                    : (($aMem !== null && $aMem >= $memWarnThreshold) ? 'warn' : 'pass');
                $metrics[] = [
                    'key' => 'memory_percent',
                    'label' => 'Memory utilization',
                    'before' => $bMem !== null ? round($bMem, 1).'%' : '—',
                    'after' => $aMem !== null ? round($aMem, 1).'%' : '—',
                    'status' => $memStatus,
                ];
            }

            // 6c. Stack / Virtual Chassis member recovery (4.5)
            $bStack = (int) ($before['stack_members'] ?? 0);
            $aStack = (int) ($after['stack_members'] ?? 0);
            if ($bStack > 1 || $aStack > 1) {
                $metrics[] = [
                    'key' => 'stack_members',
                    'label' => 'Stack / VC members',
                    'before' => (string) $bStack,
                    'after' => (string) $aStack,
                    'status' => $aStack >= $bStack ? 'pass' : 'fail',
                ];
            }

            // 6d. Interface error spike check (Section 4 — no unexpected increase in errors)
            $bErr = isset($before['port_errors']) && is_numeric($before['port_errors']) ? (int) $before['port_errors'] : null;
            $aErr = isset($after['port_errors']) && is_numeric($after['port_errors']) ? (int) $after['port_errors'] : null;
            if ($bErr !== null && $aErr !== null) {
                $errDelta = max(0, $aErr - $bErr);
                $errWarnThreshold = max(10, (int) floor($maxErrorDelta / 2));
                $errStatus = $errDelta > $maxErrorDelta
                    ? 'fail'
                    : ($errDelta >= $errWarnThreshold ? 'warn' : 'pass');
                $metrics[] = [
                    'key' => 'port_errors',
                    'label' => 'Interface errors delta',
                    'before' => (string) $bErr,
                    'after' => (string) $aErr.' (+'.$errDelta.')',
                    'status' => $errStatus,
                ];
            }

            // 6e. Authentication services operational (when reported in snapshot)
            if (array_key_exists('auth_ok', $after)) {
                $authOk = ! empty($after['auth_ok']);
                $metrics[] = [
                    'key' => 'auth_services',
                    'label' => 'Authentication services',
                    'before' => array_key_exists('auth_ok', $before) ? (! empty($before['auth_ok']) ? 'OK' : 'Degraded') : '—',
                    'after' => $authOk ? 'OK' : 'Degraded',
                    'status' => $authOk ? 'pass' : 'fail',
                ];
            }

            // 7. Active critical alerts
            $bAlerts = (int) ($before['critical_alerts'] ?? 0);
            $aAlerts = (int) ($after['critical_alerts'] ?? 0);
            $alertStatus = $aAlerts > $bAlerts
                ? 'fail'
                : ($aAlerts > 0 ? 'warn' : 'pass');
            $metrics[] = [
                'key' => 'critical_alerts',
                'label' => 'Critical alerts',
                'before' => (string) $bAlerts,
                'after' => (string) $aAlerts,
                'status' => $alertStatus,
            ];

            $devFailed = 0;
            $devWarnings = 0;
            $devStaleOnly = false;
            $devNonStaleFail = false;
            foreach ($metrics as $m) {
                $totalChecks++;
                if ($m['status'] === 'fail') {
                    $devFailed++;
                    $totalFailed++;
                    if ($m['key'] === 'fresh_poll') {
                        $hasStalePoll = true;
                        $devStaleOnly = true;
                    } else {
                        $hasNonStaleFailure = true;
                        $devNonStaleFail = true;
                    }
                } elseif ($m['status'] === 'warn') {
                    $devWarnings++;
                    $totalWarnings++;
                }
            }

            if ($devNonStaleFail) {
                $devVerdict = 'failed';
            } elseif ($devStaleOnly) {
                $devVerdict = 'pending';
            } elseif ($devWarnings > 0) {
                $devVerdict = 'warnings';
            } else {
                $devVerdict = 'passed';
            }

            $deviceResults[] = [
                'device_id' => $id,
                'hostname' => (string) ($after['hostname'] ?? $before['hostname'] ?? "device-{$id}"),
                'passed' => $devFailed === 0,
                'verdict' => $devVerdict,
                'failedChecks' => $devFailed,
                'warningChecks' => $devWarnings,
                'ports_down' => $portsDown,
                'ports_down_total' => count($portsDownAll),
                'ports_up' => $portsUp,
                'ports_up_total' => count($portsUpAll),
                'summary' => [
                    'snmp_reachable' => $aSnmp,
                    'firmware_before' => $bFw,
                    'firmware_after' => $aFw,
                    'firmware_changed' => $bFw !== $aFw && $bFw !== '—' && $aFw !== '—',
                    'ports_up_before' => $bIf,
                    'ports_up_after' => $aIf,
                    'ports_down' => $portsDown,
                    'ports_down_total' => count($portsDownAll),
                    'critical_alerts_before' => $bAlerts,
                    'critical_alerts_after' => $aAlerts,
                    'critical_alerts_new' => max(0, $aAlerts - $bAlerts),
                    'lldp_before' => $bLldp,
                    'lldp_after' => $aLldp,
                    'lldp_lost' => max(0, $bLldp - $aLldp),
                    'lacp_before' => $bLacp,
                    'lacp_after' => $aLacp,
                    'lacp_down_before' => $bLacpDown,
                    'lacp_down_after' => $aLacpDown,
                    'psu_total_before' => $bPsuTotal,
                    'psu_total_after' => $aPsuTotal,
                    'psu_failed_before' => $bPsuFailed,
                    'psu_failed_after' => $aPsuFailed,
                    'stack_before' => $bStack,
                    'stack_after' => $aStack,
                    'last_polled' => $aPoll !== '' ? $aPoll : null,
                ],
                'metrics' => $metrics,
            ];
        }

        if ($deviceResults === []) {
            $outcome = self::OUTCOME_MANUAL_INVESTIGATION;
            $verdict = 'failed';
        } elseif ($hasNonStaleFailure) {
            $outcome = self::OUTCOME_VALIDATION_FAILED;
            $verdict = 'failed';
        } elseif ($hasStalePoll) {
            $outcome = self::OUTCOME_VALIDATION_PENDING;
            $verdict = 'pending';
        } elseif ($totalWarnings > 0) {
            $outcome = self::OUTCOME_VALIDATION_WARNINGS;
            $verdict = 'warnings';
        } else {
            $outcome = self::OUTCOME_VALIDATION_SUCCESSFUL;
            $verdict = 'passed';
        }

        return [
            'passed' => $totalFailed === 0 && $deviceResults !== [],
            'outcome' => $outcome,
            'verdict' => $verdict,
            'failedChecks' => $totalFailed,
            'warningChecks' => $totalWarnings,
            'totalChecks' => $totalChecks,
            'validatedAt' => gmdate('c'),
            'devices' => $deviceResults,
        ];
    }

    /**
     * Classify the overall Task vs. Network outcome into one of the 5 explicit states:
     *   - execution_successful
     *   - validation_pending
     *   - validation_successful
     *   - validation_failed
     *   - manual_investigation_required
     *
     * @param ?array<string,mixed> $validation
     */
    public static function classifyOutcome(string $taskStatus, ?array $validation = null): string
    {
        $st = strtolower(trim($taskStatus));
        if ($st === 'ambiguous_timeout') {
            return self::OUTCOME_MANUAL_INVESTIGATION;
        }
        if ($st !== 'success') {
            return self::OUTCOME_VALIDATION_FAILED;
        }
        if ($validation === null) {
            return self::OUTCOME_EXECUTION_SUCCESSFUL;
        }
        if (! empty($validation['outcome']) && is_string($validation['outcome'])) {
            return $validation['outcome'];
        }

        return ! empty($validation['passed'])
            ? self::OUTCOME_VALIDATION_SUCCESSFUL
            : self::OUTCOME_VALIDATION_FAILED;
    }
}
