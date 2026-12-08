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

        return [
            'os' => $os,
            'platform_label' => trim((string) ($input['platform_label'] ?? '')) ?: strtoupper($os),
            'model_pattern' => $model,
            'approved_version' => $approved,
            'min_supported_version' => $minSupported,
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
            $status = self::classifyVersion($ver, $policy);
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

            if ($status === self::STATUS_UPGRADE_RECOMMENDED || $status === self::STATUS_UNSUPPORTED) {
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
                    'cve_notes' => (string) ($policy['cve_notes'] ?? ''),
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
     * Find the most specific matching firmware policy for a device's OS + hardware model.
     * Specific model patterns take precedence over wildcard `*`.
     *
     * @param list<array<string,mixed>> $policies
     * @return ?array<string,mixed>
     */
    public static function matchPolicy(string $os, string $hardware, array $policies): ?array
    {
        if ($os === '') {
            return null;
        }
        $wildcardMatch = null;
        $hwLower = strtolower(trim($hardware));

        foreach ($policies as $pol) {
            if (strtolower(trim((string) ($pol['os'] ?? ''))) !== $os) {
                continue;
            }
            $pat = strtolower(trim((string) ($pol['model_pattern'] ?? '*')));
            if ($pat === '' || $pat === '*') {
                $wildcardMatch = $pol;
                continue;
            }
            if ($hwLower !== '' && (fnmatch($pat, $hwLower) || str_starts_with($hwLower, $pat))) {
                return $pol;
            }
        }

        return $wildcardMatch;
    }

    /** Classify a device's running firmware version against its matched policy. */
    public static function classifyVersion(string $currentVersion, ?array $policy): string
    {
        if ($policy === null || trim($currentVersion) === '') {
            return self::STATUS_UNKNOWN;
        }
        $cur = self::normalizeVersion($currentVersion);
        $approved = self::normalizeVersion((string) ($policy['approved_version'] ?? ''));
        $minSup = self::normalizeVersion((string) ($policy['min_supported_version'] ?? ''));

        if ($approved === '' || $cur === '') {
            return self::STATUS_UNKNOWN;
        }
        if (version_compare($cur, $approved, '>=')) {
            return self::STATUS_APPROVED;
        }
        if ($minSup !== '' && version_compare($cur, $minSup, '<')) {
            return self::STATUS_UNSUPPORTED;
        }

        return self::STATUS_UPGRADE_RECOMMENDED;
    }

    /**
     * Extract and normalize the leading dotted version token so network vendor
     * maintenance letters (e.g. Cisco "17.9.4a" -> "17.9.4.1") compare as newer
     * than "17.9.4" rather than PHP's alpha/beta pre-release semantics.
     */
    public static function normalizeVersion(string $raw): string
    {
        $clean = trim($raw);
        if ($clean === '') {
            return '';
        }
        if (preg_match('/(\d+(?:\.\d+){1,3})([a-z])?/i', $clean, $m)) {
            $base = $m[1];
            if (! empty($m[2])) {
                $ord = ord(strtolower($m[2])) - ord('a') + 1;

                return $base.'.'.$ord;
            }

            return $base;
        }

        return strtolower($clean);
    }
}
