<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

/**
 * Structured Ansible Per-Device Results engine (Section 4.3):
 *   - Extracts structured JSON per-device results emitted by playbooks
 *     (`LIBRENMS_SEMAPHORE_RESULT: {...}`)
 *   - Automatically falls back to parsing Ansible `PLAY RECAP` lines for
 *     existing playbooks without custom markers
 *   - Enriches each device record with LibreNMS before/after snapshots and
 *     post-flight validation verdicts (snmp, uplinks, lacp, etc.)
 *   - Computes failedDeviceIds / failedHostnames to power "Retry failed devices only"
 *     and reliable rollback targeting, and exposes JSON for the LibreNMS AI plugin.
 */
final class StructuredResultService
{
    public const MARKER = 'LIBRENMS_SEMAPHORE_RESULT:';

    /**
     * Build structured per-device results from task console output + LibreNMS snapshots/validation.
     *
     * @param list<array{device_id:int,hostname:string,target?:string}> $knownDevices
     * @param ?array<int|string,array<string,mixed>> $beforeSnapshot
     * @param ?array<int|string,array<string,mixed>> $afterSnapshot
     * @param ?array<string,mixed> $validationResult
     * @return array{
     *   summary:array{total:int,success:int,changed:int,failed:int,unreachable:int},
     *   failedDeviceIds:list<int>,
     *   failedHostnames:list<string>,
     *   devices:list<array<string,mixed>>
     * }
     */
    public static function buildFromTaskOutput(
        string $plainOutput,
        array $knownDevices = [],
        ?array $beforeSnapshot = null,
        ?array $afterSnapshot = null,
        ?array $validationResult = null,
    ): array {
        $byHost = [];
        $hostToId = [];
        foreach ($knownDevices as $d) {
            $did = (int) ($d['device_id'] ?? 0);
            $hn = trim((string) ($d['hostname'] ?? ''));
            $tgt = trim((string) ($d['target'] ?? ''));
            if ($hn !== '') {
                $hostToId[strtolower($hn)] = ['device_id' => $did, 'hostname' => $hn];
            }
            if ($tgt !== '') {
                $hostToId[strtolower($tgt)] = ['device_id' => $did, 'hostname' => $hn !== '' ? $hn : $tgt];
            }
        }

        // 1. Parse explicit LIBRENMS_SEMAPHORE_RESULT: {json} markers
        foreach (preg_split('/\r?\n/', $plainOutput) ?: [] as $line) {
            $pos = strpos($line, self::MARKER);
            if ($pos === false) {
                continue;
            }
            $jsonStr = trim(substr($line, $pos + strlen(self::MARKER)));
            $decoded = json_decode($jsonStr, true);
            if (! is_array($decoded) && str_contains($jsonStr, '\"')) {
                $unescaped = rtrim($jsonStr, "\", \t");
                $unescaped = str_replace(['\"', '\\\\'], ['"', '\\'], $unescaped);
                $decoded = json_decode($unescaped, true);
            }
            if (! is_array($decoded)) {
                continue;
            }
            $host = trim((string) ($decoded['hostname'] ?? $decoded['host'] ?? ''));
            if ($host === '' && empty($decoded['device_id'])) {
                continue;
            }
            $key = strtolower($host !== '' ? $host : 'device-'.(int) $decoded['device_id']);
            $known = $hostToId[$key] ?? null;
            $byHost[$key] = [
                'device_id' => (int) ($decoded['device_id'] ?? ($known['device_id'] ?? 0)),
                'hostname' => $host !== '' ? $host : ($known['hostname'] ?? $key),
                'status' => strtolower(trim((string) ($decoded['status'] ?? 'success'))),
                'changed' => (bool) ($decoded['changed'] ?? false),
                'previous_version' => isset($decoded['previous_version']) ? (string) $decoded['previous_version'] : null,
                'current_version' => isset($decoded['current_version']) ? (string) $decoded['current_version'] : null,
                'reboot_required' => (bool) ($decoded['reboot_required'] ?? false),
                'validation' => is_array($decoded['validation'] ?? null) ? $decoded['validation'] : [],
                'source' => 'structured_marker',
            ];
        }

        // 2. Parse Ansible PLAY RECAP lines as fallback for hosts without explicit markers
        $inRecap = false;
        foreach (preg_split('/\r?\n/', $plainOutput) ?: [] as $line) {
            if (preg_match('/PLAY RECAP\s*\*+/i', $line)) {
                $inRecap = true;
                continue;
            }
            if (! $inRecap) {
                continue;
            }
            if (preg_match('/^\s*([^\s:]+)\s*:\s*ok=(\d+)\s+changed=(\d+)\s+unreachable=(\d+)\s+failed=(\d+)/i', $line, $m)) {
                $host = trim($m[1]);
                $key = strtolower($host);
                if (isset($byHost[$key])) {
                    continue;
                }
                $changed = (int) $m[3] > 0;
                $unreach = (int) $m[4] > 0;
                $failed = (int) $m[5] > 0;
                $status = $unreach ? 'unreachable' : ($failed ? 'failed' : 'success');
                $known = $hostToId[$key] ?? null;

                $byHost[$key] = [
                    'device_id' => (int) ($known['device_id'] ?? 0),
                    'hostname' => $known['hostname'] ?? $host,
                    'status' => $status,
                    'changed' => $changed,
                    'previous_version' => null,
                    'current_version' => null,
                    'reboot_required' => false,
                    'validation' => [],
                    'recap' => [
                        'ok' => (int) $m[2],
                        'changed' => (int) $m[3],
                        'unreachable' => (int) $m[4],
                        'failed' => (int) $m[5],
                    ],
                    'source' => 'play_recap',
                ];
            }
        }

        // 3. Index validation metrics by device_id for enrichment
        $valByDev = [];
        if (is_array($validationResult) && is_array($validationResult['devices'] ?? null)) {
            foreach ($validationResult['devices'] as $vd) {
                $did = (int) ($vd['device_id'] ?? 0);
                if ($did <= 0) {
                    continue;
                }
                $map = [];
                foreach ((array) ($vd['metrics'] ?? []) as $metric) {
                    $mk = (string) ($metric['key'] ?? '');
                    $ms = (string) ($metric['status'] ?? 'info');
                    if ($mk === 'snmp_reachable') {
                        $map['snmp'] = $ms === 'pass' ? 'passed' : 'failed';
                    } elseif ($mk === 'active_interfaces' || $mk === 'lldp_neighbors') {
                        $map['uplinks'] = ($map['uplinks'] ?? 'passed') === 'failed' || $ms === 'fail' ? 'failed' : 'passed';
                    } elseif ($mk === 'lacp_members') {
                        $map['lacp'] = $ms === 'pass' ? 'passed' : 'failed';
                    } elseif ($mk === 'fresh_poll') {
                        $map['fresh_poll'] = $ms === 'pass' ? 'passed' : 'failed';
                    }
                }
                $valByDev[$did] = $map;
            }
        }

        // 4. Enrich with before/after firmware versions and validation verdicts
        $devices = [];
        $summary = ['total' => 0, 'success' => 0, 'changed' => 0, 'failed' => 0, 'unreachable' => 0];
        $failedIds = [];
        $failedHosts = [];

        foreach ($byHost as $rec) {
            $did = (int) $rec['device_id'];
            if ($did > 0) {
                $bSnap = $beforeSnapshot[$did] ?? $beforeSnapshot[(string) $did] ?? null;
                $aSnap = $afterSnapshot[$did] ?? $afterSnapshot[(string) $did] ?? null;
                if ($rec['previous_version'] === null && is_array($bSnap) && ! empty($bSnap['firmware'])) {
                    $rec['previous_version'] = (string) $bSnap['firmware'];
                }
                if ($rec['current_version'] === null && is_array($aSnap) && ! empty($aSnap['firmware'])) {
                    $rec['current_version'] = (string) $aSnap['firmware'];
                }
                if (isset($valByDev[$did])) {
                    $rec['validation'] = array_merge($valByDev[$did], $rec['validation']);
                }
            }

            $summary['total']++;
            if ($rec['changed']) {
                $summary['changed']++;
            }
            if ($rec['status'] === 'unreachable') {
                $summary['unreachable']++;
                if ($did > 0) {
                    $failedIds[] = $did;
                }
                $failedHosts[] = $rec['hostname'];
            } elseif ($rec['status'] === 'failed' || $rec['status'] === 'error') {
                $summary['failed']++;
                if ($did > 0) {
                    $failedIds[] = $did;
                }
                $failedHosts[] = $rec['hostname'];
            } else {
                $summary['success']++;
            }

            $devices[] = $rec;
        }

        return [
            'summary' => $summary,
            'failedDeviceIds' => array_values(array_unique($failedIds)),
            'failedHostnames' => array_values(array_unique($failedHosts)),
            'devices' => $devices,
        ];
    }
}
