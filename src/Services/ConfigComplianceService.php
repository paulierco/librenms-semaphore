<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Network Configuration Compliance Engine (Section 4.1):
 * Evaluates and tracks fleet configuration compliance across standard network rules
 * (SNMPv3, RADIUS, TACACS+, NTP, DNS, Syslog, 802.1X, MAC auth, LLDP, Loop protection,
 * Management access restrictions, VLAN trunking, Spanning-tree).
 */
class ConfigComplianceService
{
    public const TABLE = 'semaphore_config_compliance';

    public const MARKER = 'LIBRENMS_SEMAPHORE_COMPLIANCE:';

    public const RULE_CATALOG = [
        'ntp' => 'NTP configuration',
        'syslog' => 'Syslog configuration',
        'radius' => 'RADIUS configuration',
        'tacacs' => 'TACACS+ configuration',
        'snmpv3' => 'SNMPv3 configuration',
        'dns' => 'DNS servers',
        'dot1x' => '802.1X configuration',
        'mac_auth' => 'MAC authentication',
        'lldp' => 'LLDP configuration',
        'loop_protection' => 'Loop protection',
        'mgmt_acl' => 'Management access restrictions',
        'vlan_trunk' => 'VLAN trunk configuration',
        'stp' => 'Spanning-tree parameters',
    ];

    private static bool $tableChecked = false;

    public function ensureTable(): bool
    {
        if (self::$tableChecked) {
            return true;
        }
        try {
            if (! Schema::hasTable(self::TABLE)) {
                Schema::create(self::TABLE, static function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('device_id');
                    $table->string('hostname', 160)->default('');
                    $table->string('rule_key', 64);
                    $table->string('rule_label', 120)->default('');
                    $table->string('status', 24)->default('unknown');
                    $table->string('detail', 255)->default('');
                    $table->unsignedInteger('remediation_template_id')->nullable();
                    $table->unsignedBigInteger('task_id')->nullable();
                    $table->timestamp('audited_at')->nullable();
                    $table->timestamps();

                    $table->unique(['device_id', 'rule_key'], 'semaphore_cfg_comp_dev_rule_uq');
                    $table->index(['rule_key', 'status'], 'semaphore_cfg_comp_rule_status_idx');
                });
            }
            self::$tableChecked = true;

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: semaphore_config_compliance table unavailable', ['exception' => get_class($e)]);

            return false;
        }
    }

    /**
     * Parse structured configuration compliance markers emitted by read-only audit playbooks:
     *   LIBRENMS_SEMAPHORE_COMPLIANCE: {"device_id":12,"hostname":"sw-01","rules":{"ntp":"compliant","snmpv3":"non_compliant"}}
     *
     * @param list<array{device_id:int,hostname:string,target?:string}> $knownDevices
     * @return list<array{device_id:int,hostname:string,rule_key:string,rule_label:string,status:string,detail:string}>
     */
    public static function parseAuditOutput(string $plainOutput, array $knownDevices = []): array
    {
        $hostToDev = [];
        foreach ($knownDevices as $d) {
            $did = (int) ($d['device_id'] ?? 0);
            $hn = trim((string) ($d['hostname'] ?? ''));
            if ($hn !== '') {
                $hostToDev[strtolower($hn)] = ['device_id' => $did, 'hostname' => $hn];
            }
        }

        $records = [];
        foreach (preg_split('/\r?\n/', $plainOutput) ?: [] as $line) {
            $pos = strpos($line, self::MARKER);
            if ($pos === false) {
                continue;
            }
            $jsonStr = trim(substr($line, $pos + strlen(self::MARKER)));
            $decoded = json_decode($jsonStr, true);
            if (! is_array($decoded) && str_contains($jsonStr, '\"')) {
                $unescaped = str_replace(['\"', '\\\\'], ['"', '\\'], rtrim($jsonStr, "\", \t"));
                $decoded = json_decode($unescaped, true);
            }
            if (! is_array($decoded) || ! is_array($decoded['rules'] ?? null)) {
                continue;
            }

            $hn = trim((string) ($decoded['hostname'] ?? ''));
            $known = $hn !== '' ? ($hostToDev[strtolower($hn)] ?? null) : null;
            $devId = (int) ($decoded['device_id'] ?? ($known['device_id'] ?? 0));
            if ($devId <= 0) {
                continue;
            }
            $resolvedHost = $hn !== '' ? $hn : ($known['hostname'] ?? "device-{$devId}");

            foreach ($decoded['rules'] as $rawKey => $val) {
                $ruleKey = strtolower(trim((string) $rawKey));
                if ($ruleKey === '' || ! preg_match('/\A[a-z0-9_.-]{1,64}\z/', $ruleKey)) {
                    continue;
                }
                $status = is_array($val) ? strtolower(trim((string) ($val['status'] ?? 'unknown'))) : strtolower(trim((string) $val));
                if (! in_array($status, ['compliant', 'non_compliant', 'unknown'], true)) {
                    $status = in_array($status, ['pass', 'passed', 'ok', 'true', '1'], true) ? 'compliant' : 'non_compliant';
                }
                $detail = is_array($val) ? substr(trim((string) ($val['detail'] ?? '')), 0, 255) : '';

                $records[] = [
                    'device_id' => $devId,
                    'hostname' => $resolvedHost,
                    'rule_key' => $ruleKey,
                    'rule_label' => self::RULE_CATALOG[$ruleKey] ?? ucwords(str_replace('_', ' ', $ruleKey)),
                    'status' => $status,
                    'detail' => $detail,
                ];
            }
        }

        return $records;
    }

    /**
     * Compute fleet-wide configuration compliance summary & per-rule breakdown (Section 4.1).
     *
     * @param list<array<string,mixed>> $rows
     * @return array{
     *   totalDevices:int,
     *   compliant:int,
     *   non_compliant:int,
     *   unknown:int,
     *   compliancePercent:float,
     *   rules:list<array{rule_key:string,label:string,compliant:int,non_compliant:int,total:int,percent:float}>,
     *   nonCompliantDeviceIds:list<int>
     * }
     */
    public static function summarizeFleet(array $rows, int $totalFleetDevices = 0): array
    {
        $byDev = [];
        $byRule = [];

        foreach ($rows as $r) {
            $did = (int) ($r['device_id'] ?? 0);
            $rk = (string) ($r['rule_key'] ?? '');
            $st = (string) ($r['status'] ?? 'unknown');
            if ($did <= 0 || $rk === '') {
                continue;
            }
            if (! isset($byDev[$did])) {
                $byDev[$did] = 'compliant';
            }
            if ($st === 'non_compliant') {
                $byDev[$did] = 'non_compliant';
            } elseif ($st === 'unknown' && $byDev[$did] !== 'non_compliant') {
                $byDev[$did] = 'unknown';
            }

            if (! isset($byRule[$rk])) {
                $byRule[$rk] = [
                    'rule_key' => $rk,
                    'label' => (string) ($r['rule_label'] ?: (self::RULE_CATALOG[$rk] ?? $rk)),
                    'compliant' => 0,
                    'non_compliant' => 0,
                    'total' => 0,
                ];
            }
            $byRule[$rk]['total']++;
            if ($st === 'compliant') {
                $byRule[$rk]['compliant']++;
            } elseif ($st === 'non_compliant') {
                $byRule[$rk]['non_compliant']++;
            }
        }

        $compliant = 0;
        $nonCompliant = 0;
        $unknown = 0;
        $nonCompliantIds = [];

        foreach ($byDev as $did => $st) {
            if ($st === 'compliant') {
                $compliant++;
            } elseif ($st === 'non_compliant') {
                $nonCompliant++;
                $nonCompliantIds[] = (int) $did;
            } else {
                $unknown++;
            }
        }

        $total = max($totalFleetDevices, count($byDev));
        if ($totalFleetDevices > count($byDev)) {
            $unknown += ($totalFleetDevices - count($byDev));
        }

        $ruleRows = [];
        foreach ($byRule as $r) {
            $ruleRows[] = $r + [
                'percent' => $r['total'] > 0 ? round(($r['compliant'] / $r['total']) * 100, 1) : 0.0,
            ];
        }
        usort($ruleRows, static fn (array $a, array $b): int => ($b['percent'] <=> $a['percent']) ?: strcasecmp($a['label'], $b['label']));

        return [
            'totalDevices' => $total,
            'compliant' => $compliant,
            'non_compliant' => $nonCompliant,
            'unknown' => $unknown,
            'compliancePercent' => $total > 0 ? round(($compliant / $total) * 100, 1) : 0.0,
            'rules' => $ruleRows,
            'nonCompliantDeviceIds' => array_values(array_unique($nonCompliantIds)),
        ];
    }

    /** @param list<array{device_id:int,hostname:string,rule_key:string,rule_label:string,status:string,detail:string}> $records */
    public function upsertResults(array $records, ?int $taskId = null): int
    {
        if ($records === [] || ! $this->ensureTable()) {
            return 0;
        }
        $now = now();
        $count = 0;
        foreach ($records as $rec) {
            $payload = [
                'device_id' => (int) $rec['device_id'],
                'hostname' => substr((string) $rec['hostname'], 0, 160),
                'rule_key' => substr((string) $rec['rule_key'], 0, 64),
                'rule_label' => substr((string) $rec['rule_label'], 0, 120),
                'status' => substr((string) $rec['status'], 0, 24),
                'detail' => substr((string) ($rec['detail'] ?? ''), 0, 255),
                'task_id' => $taskId,
                'audited_at' => $now,
                'updated_at' => $now,
            ];
            $existing = DB::table(self::TABLE)
                ->where('device_id', $payload['device_id'])
                ->where('rule_key', $payload['rule_key'])
                ->first();
            if ($existing !== null) {
                DB::table(self::TABLE)->where('id', $existing->id)->update($payload);
            } else {
                $payload['created_at'] = $now;
                DB::table(self::TABLE)->insert($payload);
            }
            $count++;
        }

        return $count;
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        if (! $this->ensureTable()) {
            return [];
        }
        $out = [];
        foreach (DB::table(self::TABLE)->orderBy('device_id')->orderBy('rule_key')->get() as $row) {
            $out[] = [
                'device_id' => (int) ($row->device_id ?? 0),
                'hostname' => (string) ($row->hostname ?? ''),
                'rule_key' => (string) ($row->rule_key ?? ''),
                'rule_label' => (string) ($row->rule_label ?? ''),
                'status' => (string) ($row->status ?? 'unknown'),
                'detail' => (string) ($row->detail ?? ''),
                'task_id' => isset($row->task_id) ? (int) $row->task_id : null,
                'audited_at' => (string) ($row->audited_at ?? ''),
            ];
        }

        return $out;
    }
}
