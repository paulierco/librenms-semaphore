<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use InvalidArgumentException;

/**
 * Pure Firmware Management & Compliance evaluation engine (Section 7):
 *   - Evaluates LibreNMS devices against an offline-importable approved firmware matrix
 *   - Classifies devices into: approved, upgrade_recommended, unsupported, unknown
 *   - Computes fleet compliance %, per-platform compliance breakdown, and vulnerable device lists
 *   - Parses offline JSON or CSV firmware/vulnerability catalogs (zero internet access required)
 */
final class FirmwareComplianceService
{
    public const STATUS_APPROVED = 'approved';
    public const STATUS_UPGRADE_RECOMMENDED = 'upgrade_recommended';
    public const STATUS_UNAPPROVED = 'unapproved';
    public const STATUS_UNSUPPORTED = 'unsupported';
    public const STATUS_UNKNOWN = 'unknown';

    /**
     * Validate a single firmware policy entry.
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function validatePolicy(array $input): array
    {
        $os = strtolower(trim((string) ($input['os'] ?? '')));
        if ($os === '' || ! preg_match('/\A[a-z0-9._-]{1,64}\z/', $os)) {
            throw new InvalidArgumentException('OS identifier must be 1–64 alphanumeric/dot/dash/underscore characters (e.g. aos8, iosxe).');
        }
        $approved = trim((string) ($input['approved_version'] ?? ''));
        if ($approved === '' || strlen($approved) > 80) {
            throw new InvalidArgumentException("Approved version is required for OS '{$os}'.");
        }
        $minSupported = trim((string) ($input['min_supported_version'] ?? ''));
        $model = trim((string) ($input['model_pattern'] ?? '*')) ?: '*';
        $sha = strtolower(trim((string) ($input['image_sha256'] ?? '')));
        if ($sha !== '' && ! preg_match('/\A[0-9a-f]{64}\z/', $sha)) {
            throw new InvalidArgumentException('Image SHA-256 checksum must be a 64-character hex string.');
        }

        $parseDate = static function (mixed $raw, string $field): ?string {
            $s = trim((string) ($raw ?? ''));
            if ($s === '') {
                return null;
            }
            if (! preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $s)) {
                throw new InvalidArgumentException("{$field} must use YYYY-MM-DD format.");
            }

            return $s;
        };

        $severity = strtolower(trim((string) ($input['cve_severity'] ?? 'none')));
        if (! in_array($severity, ['none', 'low', 'medium', 'high', 'critical'], true)) {
            $severity = 'none';
        }

        return [
            'os' => $os,
            'platform_label' => trim((string) ($input['platform_label'] ?? '')) ?: strtoupper($os),
            'model_pattern' => $model,
            'approved_version' => $approved,
            'min_supported_version' => $minSupported,
            'approved_branches' => trim((string) ($input['approved_branches'] ?? '')),
            'prohibited_versions' => trim((string) ($input['prohibited_versions'] ?? '')),
            'end_of_sale_date' => $parseDate($input['end_of_sale_date'] ?? null, 'end_of_sale_date'),
            'end_of_support_date' => $parseDate($input['end_of_support_date'] ?? null, 'end_of_support_date'),
            'end_of_security_date' => $parseDate($input['end_of_security_date'] ?? null, 'end_of_security_date'),
            'cve_severity' => $severity,
            'required_intermediate_version' => trim((string) ($input['required_intermediate_version'] ?? '')),
            'min_bootloader_version' => trim((string) ($input['min_bootloader_version'] ?? '')),
            'local_image_location' => trim((string) ($input['local_image_location'] ?? '')),
            'checksum_verified' => ! empty($input['checksum_verified']) && ! in_array(strtolower((string) $input['checksum_verified']), ['0', 'false', 'no'], true),
            'image_filename' => trim((string) ($input['image_filename'] ?? '')),
            'image_sha256' => $sha,
            'cve_notes' => trim((string) ($input['cve_notes'] ?? '')),
            'upgrade_template_id' => ! empty($input['upgrade_template_id']) && is_numeric($input['upgrade_template_id'])
                ? (int) $input['upgrade_template_id']
                : null,
        ];
    }

    /**
     * Parse an offline-imported JSON array or CSV catalog of approved firmware versions & CVEs.
     *
     * CSV header: os,platform_label,model_pattern,approved_version,min_supported_version,image_filename,image_sha256,cve_notes,upgrade_template_id
     *
     * @return list<array<string,mixed>>
     */
    public static function parseOfflineImport(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Import payload is empty.');
        }

        if (str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);
            if (! is_array($decoded)) {
                throw new InvalidArgumentException('Invalid JSON firmware catalog.');
            }
            $rows = isset($decoded['policies']) && is_array($decoded['policies'])
                ? $decoded['policies']
                : (isset($decoded['os']) ? [$decoded] : $decoded);
            $out = [];
            foreach ($rows as $r) {
                if (is_array($r)) {
                    $out[] = self::validatePolicy($r);
                }
            }
            if ($out === []) {
                throw new InvalidArgumentException('No valid firmware policy entries found in JSON.');
            }

            return $out;
        }

        // CSV import
        $lines = preg_split('/\r?\n/', $trimmed) ?: [];
        $headers = null;
        $out = [];
        foreach ($lines as $line) {
            if (trim($line) === '' || str_starts_with(trim($line), '#')) {
                continue;
            }
            $cols = str_getcsv($line);
            if ($headers === null) {
                $headers = array_map(static fn ($h): string => strtolower(trim((string) $h)), $cols);
                continue;
            }
            $row = [];
            foreach ($headers as $idx => $key) {
                $row[$key] = trim((string) ($cols[$idx] ?? ''));
            }
            $out[] = self::validatePolicy($row);
        }
        if ($out === []) {
            throw new InvalidArgumentException('No valid firmware policy rows found in CSV.');
        }

        return $out;
    }

    /**
     * Evaluate fleet firmware compliance against the configured policy matrix.
     *
     * @param list<array{device_id:int,hostname:string,os:string,hardware:string,version:string,location?:string}> $devices
     * @param list<array<string,mixed>> $policies
     * @return array{
     *   total:int,
     *   counts:array{approved:int,upgrade_recommended:int,unsupported:int,unknown:int},
     *   compliancePercent:float,
     *   platforms:list<array{os:string,label:string,total:int,approved:int,percent:float}>,
     *   nonCompliant:list<array<string,mixed>>,
     *   nonCompliantDeviceIds:list<int>
     * }
     */
    public static function evaluateFleet(array $devices, array $policies): array
    {
        $counts = [
            self::STATUS_APPROVED => 0,
            self::STATUS_UPGRADE_RECOMMENDED => 0,
            self::STATUS_UNAPPROVED => 0,
            self::STATUS_UNSUPPORTED => 0,
            self::STATUS_UNKNOWN => 0,
        ];
        $platforms = [];
        $nonCompliant = [];

        foreach ($devices as $dev) {
            $os = strtolower(trim((string) ($dev['os'] ?? '')));
            $hw = trim((string) ($dev['hardware'] ?? ''));
            $ver = trim((string) ($dev['version'] ?? ''));

            $policy = self::matchPolicy($os, $hw, $policies);
            $status = self::classifyVersion($ver, $policy, $os);
            $counts[$status]++;

            $platKey = $os !== '' ? $os : 'unknown';
            $platLabel = ($policy !== null && ! empty($policy['platform_label']))
                ? (string) $policy['platform_label']
                : ($os !== '' ? strtoupper($os) : 'Unknown');

            if (! isset($platforms[$platKey])) {
                $platforms[$platKey] = ['os' => $platKey, 'label' => $platLabel, 'total' => 0, 'approved' => 0];
            }
            $platforms[$platKey]['total']++;
            if ($status === self::STATUS_APPROVED) {
                $platforms[$platKey]['approved']++;
            }

            if (in_array($status, [self::STATUS_UPGRADE_RECOMMENDED, self::STATUS_UNAPPROVED, self::STATUS_UNSUPPORTED], true)) {
                $upgradePath = self::buildUpgradePath($ver, $policy, $os);
                $lifecycleWarnings = self::evaluateLifecycleWarnings($policy);
                $nonCompliant[] = [
                    'device_id' => (int) ($dev['device_id'] ?? 0),
                    'hostname' => (string) ($dev['hostname'] ?? ''),
                    'os' => $os,
                    'hardware' => $hw,
                    'location' => (string) ($dev['location'] ?? ''),
                    'current_version' => $ver !== '' ? $ver : 'unknown',
                    'approved_version' => (string) ($policy['approved_version'] ?? ''),
                    'min_supported_version' => (string) ($policy['min_supported_version'] ?? ''),
                    'status' => $status,
                    'cve_severity' => (string) ($policy['cve_severity'] ?? 'none'),
                    'cve_notes' => (string) ($policy['cve_notes'] ?? ''),
                    'upgrade_path' => $upgradePath,
                    'min_bootloader_version' => (string) ($policy['min_bootloader_version'] ?? ''),
                    'local_image_location' => (string) ($policy['local_image_location'] ?? ''),
                    'checksum_verified' => ! empty($policy['checksum_verified']),
                    'lifecycle_warnings' => $lifecycleWarnings,
                    'upgrade_template_id' => $policy['upgrade_template_id'] ?? null,
                ];
            }
        }

        $total = count($devices);
        $compliancePct = $total > 0 ? round(($counts[self::STATUS_APPROVED] / $total) * 100, 1) : 0.0;

        $platRows = [];
        foreach ($platforms as $p) {
            $platRows[] = [
                'os' => $p['os'],
                'label' => $p['label'],
                'total' => $p['total'],
                'approved' => $p['approved'],
                'percent' => $p['total'] > 0 ? round(($p['approved'] / $p['total']) * 100, 1) : 0.0,
            ];
        }
        usort($platRows, static fn (array $a, array $b): int => ($b['total'] <=> $a['total']) ?: strcasecmp($a['label'], $b['label']));

        return [
            'total' => $total,
            'counts' => $counts,
            'compliancePercent' => $compliancePct,
            'platforms' => $platRows,
            'nonCompliant' => $nonCompliant,
            'nonCompliantDeviceIds' => array_values(array_unique(array_map(static fn (array $r): int => (int) $r['device_id'], $nonCompliant))),
        ];
    }

    /**
     * Find the most specific matching firmware policy for a device's OS + hardware model (2.13).
     * Deterministic precedence regardless of input ordering:
     *   1. Exact hardware model match (no wildcards)
     *   2. Most specific wildcard/prefix pattern (most literal non-wildcard characters, then longest)
     *   3. OS wildcard `*` fallback
     *
     * @param list<array<string,mixed>> $policies
     * @return ?array<string,mixed>
     */
    public static function matchPolicy(string $os, string $hardware, array $policies): ?array
    {
        $osLower = strtolower(trim($os));
        if ($osLower === '') {
            return null;
        }
        $hwLower = strtolower(trim($hardware));
        $bestPolicy = null;
        $bestScore = -1;

        foreach ($policies as $pol) {
            if (strtolower(trim((string) ($pol['os'] ?? ''))) !== $osLower) {
                continue;
            }
            $pat = strtolower(trim((string) ($pol['model_pattern'] ?? '*')));
            $score = -1;

            if ($pat === '' || $pat === '*') {
                $score = 1;
            } elseif ($hwLower !== '') {
                $hasWildcard = str_contains($pat, '*') || str_contains($pat, '?');
                if (! $hasWildcard && $pat === $hwLower) {
                    // Exact hardware model match always wins
                    $score = 100000 + strlen($pat);
                } elseif (fnmatch($pat, $hwLower) || (! $hasWildcard && str_starts_with($hwLower, $pat))) {
                    $literalLen = strlen(str_replace(['*', '?'], '', $pat));
                    $score = 1000 + ($literalLen * 10) + strlen($pat);
                }
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestPolicy = $pol;
            }
        }

        return $bestPolicy;
    }

    /**
     * Classify a device's running firmware version against its matched policy using
     * strict approved version matching (2.7) and vendor-aware version comparison (2.8).
     *
     * Newer versions NOT in the explicit approved list are classified as `unapproved`
     * (never auto-approved).
     */
    public static function classifyVersion(string $currentVersion, ?array $policy, string $os = ''): string
    {
        if ($policy === null || trim($currentVersion) === '') {
            return self::STATUS_UNKNOWN;
        }
        $effOs = strtolower(trim($os !== '' ? $os : (string) ($policy['os'] ?? '')));
        $curTuple = self::parseVendorVersion($effOs, $currentVersion);
        if ($curTuple === []) {
            return self::STATUS_UNKNOWN;
        }

        // 1. Check explicit prohibited versions list if provided
        $prohibitedRaw = trim((string) ($policy['prohibited_versions'] ?? ''));
        if ($prohibitedRaw !== '') {
            foreach (explode(',', $prohibitedRaw) as $pVer) {
                $pTuple = self::parseVendorVersion($effOs, $pVer);
                if ($pTuple !== [] && self::compareTuples($curTuple, $pTuple) === 0) {
                    return self::STATUS_UNSUPPORTED;
                }
            }
        }

        // 2. Parse explicit approved version list (supports single version or comma-separated list)
        $approvedRaw = trim((string) ($policy['approved_version'] ?? ''));
        $approvedTuples = [];
        foreach (explode(',', $approvedRaw) as $aVer) {
            $t = self::parseVendorVersion($effOs, $aVer);
            if ($t !== []) {
                $approvedTuples[] = $t;
            }
        }
        if ($approvedTuples === []) {
            return self::STATUS_UNKNOWN;
        }

        // Exact match against any explicitly approved version
        $highestApproved = $approvedTuples[0];
        foreach ($approvedTuples as $aTuple) {
            if (self::compareTuples($curTuple, $aTuple) === 0) {
                return self::STATUS_APPROVED;
            }
            if (self::compareTuples($aTuple, $highestApproved) > 0) {
                $highestApproved = $aTuple;
            }
        }

        // 3. Check minimum supported version
        $minRaw = trim((string) ($policy['min_supported_version'] ?? ''));
        if ($minRaw !== '') {
            $minTuple = self::parseVendorVersion($effOs, $minRaw);
            if ($minTuple !== [] && self::compareTuples($curTuple, $minTuple) < 0) {
                return self::STATUS_UNSUPPORTED;
            }
        }

        // 4. Newer than approved (and not in explicit approved list) -> unapproved (2.7)
        if (self::compareTuples($curTuple, $highestApproved) > 0) {
            return self::STATUS_UNAPPROVED;
        }

        return self::STATUS_UPGRADE_RECOMMENDED;
    }

    /**
     * Vendor-aware firmware version comparison (2.8):
     *   - Alcatel-Lucent AOS6/AOS7/AOS8: preserves all numeric segments + `.R(\d+)` revision
     *     (e.g. 8.10.93.R01 < 8.10.93.R02 < 8.10.93.R03; 6.4.6.440.R01 < 6.4.6.440.R02)
     *   - Cisco IOS / IOS-XE / NX-OS: preserves dotted numbers, parenthesized builds, and
     *     trailing maintenance letters (e.g. 17.9.4 < 17.9.4a < 17.12.1; 10.3(4) < 10.3(4a))
     *   - FortiOS / Aruba AOS-CX / MikroTik RouterOS / Generic: dotted numeric tuples + suffix
     */
    public static function compareVendorVersions(string $os, string $a, string $b): int
    {
        return self::compareTuples(
            self::parseVendorVersion($os, $a),
            self::parseVendorVersion($os, $b)
        );
    }

    /** @return list<int> */
    public static function parseVendorVersion(string $os, string $raw): array
    {
        $clean = trim($raw);
        if ($clean === '') {
            return [];
        }
        $osKey = strtolower(trim($os));

        // Alcatel-Lucent OmniSwitch AOS6 / AOS7 / AOS8: e.g. "8.10.93.R01", "6.4.6.440.R02"
        if (in_array($osKey, ['aos', 'aos6', 'aos7', 'aos8'], true)
            || preg_match('/\d+(?:\.\d+){2,4}\.R\d+/i', $clean)) {
            if (preg_match('/(\d+(?:\.\d+){1,4})(?:\.R(\d+))?/i', $clean, $m)) {
                $nums = array_map('intval', explode('.', $m[1]));
                $nums[] = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;

                return $nums;
            }
        }

        // Cisco IOS / IOS-XE / NX-OS: e.g. "17.9.4a", "10.3(4a)", "15.2(7)E8"
        if (in_array($osKey, ['ios', 'iosxe', 'nxos'], true)) {
            if (preg_match('/(\d+(?:\.\d+){1,3})(?:\((\d+)([a-z])?\))?(?:([a-z])(\d*))?/i', $clean, $m)) {
                $nums = array_map('intval', explode('.', $m[1]));
                if (isset($m[2]) && $m[2] !== '') {
                    $nums[] = (int) $m[2];
                }
                if (! empty($m[3])) {
                    $nums[] = ord(strtolower($m[3])) - ord('a') + 1;
                } elseif (! empty($m[4])) {
                    $nums[] = ord(strtolower($m[4])) - ord('a') + 1;
                    if (isset($m[5]) && $m[5] !== '') {
                        $nums[] = (int) $m[5];
                    }
                } else {
                    $nums[] = 0;
                }

                return $nums;
            }
        }

        // Generic / FortiOS / Aruba AOS-CX / MikroTik RouterOS
        if (preg_match('/(\d+(?:\.\d+){1,4})([a-z])?/i', $clean, $m)) {
            $nums = array_map('intval', explode('.', $m[1]));
            if (! empty($m[2])) {
                $nums[] = ord(strtolower($m[2])) - ord('a') + 1;
            }

            return $nums;
        }

        return [];
    }

    /**
     * Compare two integer version tuples (shorter tuple zero-padded on the right).
     * @param list<int> $a
     * @param list<int> $b
     */
    private static function compareTuples(array $a, array $b): int
    {
        $len = max(count($a), count($b));
        for ($i = 0; $i < $len; $i++) {
            $va = $a[$i] ?? 0;
            $vb = $b[$i] ?? 0;
            if ($va !== $vb) {
                return $va <=> $vb;
            }
        }

        return 0;
    }

    /**
     * Compute multi-hop upgrade path when a required intermediate version is defined (4.7).
     *
     * @param ?array<string,mixed> $policy
     * @return list<string>
     */
    public static function buildUpgradePath(string $currentVersion, ?array $policy, string $os = ''): array
    {
        if ($policy === null || trim($currentVersion) === '') {
            return [];
        }
        $target = trim(explode(',', (string) ($policy['approved_version'] ?? ''))[0] ?? '');
        if ($target === '') {
            return [];
        }
        $inter = trim((string) ($policy['required_intermediate_version'] ?? ''));
        $effOs = $os !== '' ? $os : (string) ($policy['os'] ?? '');
        if ($inter !== '' && self::compareVendorVersions($effOs, $currentVersion, $inter) < 0) {
            return [$currentVersion, $inter, $target];
        }

        return [$currentVersion, $target];
    }

    /**
     * Evaluate vendor End-of-Sale / End-of-Support / End-of-Security lifecycle dates (4.7).
     *
     * @param ?array<string,mixed> $policy
     * @return list<string>
     */
    public static function evaluateLifecycleWarnings(?array $policy, ?string $today = null): array
    {
        if ($policy === null) {
            return [];
        }
        $nowStr = $today ?? gmdate('Y-m-d');
        $nowTs = strtotime($nowStr) ?: time();
        $warnThreshold = $nowTs + (180 * 86400);
        $warnings = [];

        $checks = [
            'end_of_security_date' => 'End of Security Updates',
            'end_of_support_date' => 'End of Support',
            'end_of_sale_date' => 'End of Sale',
        ];
        foreach ($checks as $key => $label) {
            $d = trim((string) ($policy[$key] ?? ''));
            if ($d === '' || ($ts = strtotime($d)) === false) {
                continue;
            }
            if ($ts <= $nowTs) {
                $warnings[] = "{$label} reached ({$d})";
            } elseif ($ts <= $warnThreshold) {
                $warnings[] = "{$label} approaching ({$d})";
            }
        }

        return $warnings;
    }

    /**
     * Build a structured multi-stage firmware upgrade plan with independent success criteria
     * and recovery handling per stage (Section 4.8).
     *
     * @param array{device_id?:int,hostname?:string,os?:string,hardware?:string,version?:string} $device
     * @param ?array<string,mixed> $policy
     * @return array{
     *   device_id:int,
     *   hostname:string,
     *   current_version:string,
     *   target_version:string,
     *   multi_hop:bool,
     *   stages:list<array{stage:int,key:string,title:string,target_version:?string,success_criteria:list<string>,recovery:string}>
     * }
     */
    public static function buildMultiStagePlan(array $device, ?array $policy): array
    {
        $cur = trim((string) ($device['version'] ?? ''));
        $os = strtolower(trim((string) ($device['os'] ?? ($policy['os'] ?? ''))));
        $target = $policy !== null ? trim(explode(',', (string) ($policy['approved_version'] ?? ''))[0] ?? '') : '';
        $inter = $policy !== null ? trim((string) ($policy['required_intermediate_version'] ?? '')) : '';
        $minBoot = $policy !== null ? trim((string) ($policy['min_bootloader_version'] ?? '')) : '';
        $needsHop = $inter !== '' && $cur !== '' && self::compareVendorVersions($os, $cur, $inter) < 0;

        $stages = [];
        $num = 1;

        $stage1Criteria = ['Hardware model matches approved firmware policy', 'SNMP poll fresh & PSU redundancy healthy', 'Flash storage >= 10% free'];
        if ($minBoot !== '') {
            $stage1Criteria[] = "Bootloader version >= {$minBoot}";
        }
        if ($policy !== null && ! empty($policy['image_sha256'])) {
            $stage1Criteria[] = 'Firmware image SHA-256 verified';
        }
        $stages[] = [
            'stage' => $num++,
            'key' => 'preflight_and_bootloader',
            'title' => 'Hardware & bootloader compatibility check',
            'target_version' => $cur !== '' ? $cur : null,
            'success_criteria' => $stage1Criteria,
            'recovery' => 'Abort upgrade before touching device flash; resolve hardware/bootloader/storage blockers first.',
        ];

        if ($needsHop) {
            $stages[] = [
                'stage' => $num++,
                'key' => 'intermediate_upgrade',
                'title' => "Intermediate approved release ({$inter})",
                'target_version' => $inter,
                'success_criteria' => [
                    'Semaphore task completes with status=success',
                    'Device recovers and completes a fresh LibreNMS SNMP poll',
                    "Reported firmware version equals {$inter}",
                    'Uplinks, LLDP neighbors, LACP members, and stack/VC members match baseline',
                ],
                'recovery' => 'Pause rollout before target stage; keep maintenance active and trigger rollback template if device is degraded.',
            ];
        }

        if ($target !== '') {
            $stages[] = [
                'stage' => $num++,
                'key' => 'target_upgrade',
                'title' => "Target approved release ({$target})",
                'target_version' => $target,
                'success_criteria' => [
                    'Semaphore task completes with status=success',
                    'Device recovers and completes a fresh LibreNMS SNMP poll',
                    "Reported firmware version equals {$target}",
                    'Zero new critical LibreNMS alerts after soak period',
                ],
                'recovery' => 'Auto-pause rollout and trigger validated rollback template to restore previous working release.',
            ];
        }

        $stages[] = [
            'stage' => $num++,
            'key' => 'final_compliance',
            'title' => 'Final compliance verification & LibreNMS rediscovery',
            'target_version' => $target !== '' ? $target : null,
            'success_criteria' => [
                'LibreNMS device discovery refreshed',
                'Firmware compliance engine classifies device as approved',
                'Oxidized post-change configuration backup recorded',
            ],
            'recovery' => 'Flag device for manual review if LibreNMS inventory does not reflect target version.',
        ];

        return [
            'device_id' => (int) ($device['device_id'] ?? 0),
            'hostname' => (string) ($device['hostname'] ?? ''),
            'current_version' => $cur,
            'target_version' => $target,
            'multi_hop' => $needsHop,
            'stages' => $stages,
        ];
    }

    /** Legacy normalized string helper (kept for backward compatibility). */
    public static function normalizeVersion(string $raw, string $os = ''): string
    {
        $tuple = self::parseVendorVersion($os, $raw);

        return $tuple !== [] ? implode('.', $tuple) : strtolower(trim($raw));
    }
}
