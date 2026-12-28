<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use InvalidArgumentException;

/**
 * Pure policy engine for Explicit Template Risk Classification (3.9) and
 * Strict Device OS/Model Compatibility Enforcement (3.10).
 */
final class TemplatePolicyService
{
    public const RISK_READ_ONLY = 'read_only';
    public const RISK_LOW = 'low';
    public const RISK_MEDIUM = 'medium';
    public const RISK_HIGH = 'high';
    public const RISK_CRITICAL = 'critical';

    public const RISK_LEVELS = [
        self::RISK_READ_ONLY,
        self::RISK_LOW,
        self::RISK_MEDIUM,
        self::RISK_HIGH,
        self::RISK_CRITICAL,
    ];

    public const RISK_META = [
        self::RISK_READ_ONLY => ['label' => 'Read-only', 'policy' => 'Immediate', 'confirm' => false, 'maintenance' => false, 'approval' => false],
        self::RISK_LOW => ['label' => 'Low', 'policy' => 'Audit', 'confirm' => false, 'maintenance' => false, 'approval' => false],
        self::RISK_MEDIUM => ['label' => 'Medium', 'policy' => 'Confirmation', 'confirm' => true, 'maintenance' => false, 'approval' => false],
        self::RISK_HIGH => ['label' => 'High', 'policy' => 'Maintenance & approval', 'confirm' => true, 'maintenance' => true, 'approval' => true],
        self::RISK_CRITICAL => ['label' => 'Critical', 'policy' => 'Multiple approvals', 'confirm' => true, 'maintenance' => true, 'approval' => true],
    ];

    /**
     * Resolve effective policy for a Semaphore template (combining explicit DB metadata
     * with safe fallback defaults when no explicit policy has been configured yet).
     *
     * @param ?array<string,mixed> $explicit Explicit DB row from TemplatePolicyStore
     * @return array<string,mixed>
     */
    public static function resolveEffectivePolicy(int $templateId, string $templateName, ?array $explicit = null): array
    {
        if ($explicit !== null) {
            $risk = self::normalizeRisk((string) ($explicit['risk_level'] ?? self::RISK_LOW));
            $meta = self::RISK_META[$risk];

            return [
                'template_id' => $templateId,
                'policy_source' => 'explicit',
                'risk_level' => $risk,
                'risk_label' => $meta['label'],
                'risk_policy' => $meta['policy'],
                'requires_confirm' => $meta['confirm'],
                'safe_dry_run' => $risk === self::RISK_READ_ONLY || SemaphorePolicy::isDryRunBypassAllowed($templateId),
                'supported_os' => array_values($explicit['supported_os'] ?? []),
                'supported_models' => array_values($explicit['supported_models'] ?? []),
                'require_maintenance' => ! empty($explicit['require_maintenance']),
                'require_backup' => ! empty($explicit['require_backup']),
                'require_approval' => ! empty($explicit['require_approval']),
                'required_approvals' => $risk === self::RISK_CRITICAL ? 2 : 1,
                'max_parallel_hosts' => isset($explicit['max_parallel_hosts']) && is_numeric($explicit['max_parallel_hosts'])
                    ? max(1, (int) $explicit['max_parallel_hosts'])
                    : null,
            ];
        }

        // Fallback when no explicit policy row exists yet: derive from existing confirm_keywords heuristic.
        $isDisruptive = SemaphorePolicy::requiresTypedConfirmation($templateName);
        $risk = $isDisruptive ? self::RISK_HIGH : self::RISK_LOW;
        $meta = self::RISK_META[$risk];

        return [
            'template_id' => $templateId,
            'policy_source' => 'heuristic',
            'risk_level' => $risk,
            'risk_label' => $meta['label'],
            'risk_policy' => $meta['policy'],
            'requires_confirm' => $isDisruptive,
            'safe_dry_run' => SemaphorePolicy::isDryRunBypassAllowed($templateId),
            'supported_os' => [],
            'supported_models' => [],
            'require_maintenance' => false,
            'require_backup' => false,
            'require_approval' => false,
            'required_approvals' => 1,
            'max_parallel_hosts' => null,
        ];
    }

    /**
     * Validate and normalize submitted policy attributes for storage.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function validatePolicyInput(array $input): array
    {
        $templateId = (int) ($input['template_id'] ?? 0);
        if ($templateId <= 0) {
            throw new InvalidArgumentException('Template ID must be a positive integer.');
        }

        $projectId = max(0, (int) ($input['project_id'] ?? 0));
        $risk = self::normalizeRisk((string) ($input['risk_level'] ?? $input['risk'] ?? self::RISK_LOW), true);

        $osList = self::parsePatternList($input['supported_os'] ?? [], 'supported OS');
        $modelList = self::parsePatternList($input['supported_models'] ?? [], 'supported model');

        $reqs = is_array($input['requirements'] ?? null) ? $input['requirements'] : [];
        $reqMaint = ! empty($input['require_maintenance']) || ! empty($reqs['maintenance']);
        $reqBackup = ! empty($input['require_backup']) || ! empty($reqs['backup']);
        $reqApproval = ! empty($input['require_approval']) || ! empty($reqs['approval']);

        $rawMax = $input['max_parallel_hosts'] ?? null;
        $maxParallel = null;
        if ($rawMax !== null && $rawMax !== '') {
            if (! is_numeric($rawMax) || (int) $rawMax < 1 || (int) $rawMax > 500) {
                throw new InvalidArgumentException('max_parallel_hosts must be an integer between 1 and 500.');
            }
            $maxParallel = (int) $rawMax;
        }

        return [
            'project_id' => $projectId,
            'template_id' => $templateId,
            'risk_level' => $risk,
            'supported_os' => $osList,
            'supported_models' => $modelList,
            'require_maintenance' => $reqMaint,
            'require_backup' => $reqBackup,
            'require_approval' => $reqApproval,
            'max_parallel_hosts' => $maxParallel,
        ];
    }

    /**
     * Parse a JSON or lightweight YAML policy block (matching the 3.10 YAML schema).
     *
     * @return array<string,mixed>
     */
    public static function parseYamlOrJson(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Policy definition cannot be empty.');
        }

        if (str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);
            if (! is_array($decoded)) {
                throw new InvalidArgumentException('Invalid JSON policy definition.');
            }

            return self::validatePolicyInput($decoded);
        }

        // Lightweight safe YAML subset parser (scalars, nested `requirements:` map, and `- item` lists).
        $data = [];
        $section = null;
        foreach (preg_split('/\r?\n/', $trimmed) ?: [] as $line) {
            $clean = preg_replace('/\s+#.*$/', '', $line);
            if (! is_string($clean) || trim($clean) === '' || str_starts_with(trim($clean), '#')) {
                continue;
            }
            if (preg_match('/^\s+-\s+(.+)$/', $clean, $m)) {
                if ($section === null) {
                    throw new InvalidArgumentException('Unexpected YAML list item outside a key.');
                }
                if (! isset($data[$section]) || ! is_array($data[$section])) {
                    $data[$section] = [];
                }
                $data[$section][] = trim($m[1], " \t\"'");
                continue;
            }
            if (preg_match('/^(\s+)([a-zA-Z0-9_]+)\s*:\s*(.*)$/', $clean, $m) && $section === 'requirements') {
                if (! isset($data['requirements']) || ! is_array($data['requirements'])) {
                    $data['requirements'] = [];
                }
                $val = strtolower(trim($m[3], " \t\"'"));
                $data['requirements'][$m[2]] = in_array($val, ['true', '1', 'yes', 'on'], true);
                continue;
            }
            if (preg_match('/^([a-zA-Z0-9_]+)\s*:\s*(.*)$/', $clean, $m)) {
                $key = $m[1];
                $val = trim($m[2], " \t\"'");
                if ($val === '') {
                    $section = $key;
                    $data[$key] = [];
                } else {
                    $section = null;
                    $data[$key] = $val;
                }
            }
        }

        return self::validatePolicyInput($data);
    }

    /**
     * Enforce strict OS, hardware model, and max_parallel_hosts compatibility (3.10)
     * across target devices before Semaphore execution.
     *
     * @param array<string,mixed> $policy Resolved policy from resolveEffectivePolicy()
     * @param list<array{device_id:int,hostname:string,os:string,hardware:string}> $devices
     * @return array{
     *   compatible:bool,
     *   incompatible:list<array{device_id:int,hostname:string,os:string,hardware:string,reason:string}>,
     *   exceedsMaxParallel:bool,
     *   maxParallelHosts:?int
     * }
     */
    public static function checkCompatibility(array $policy, array $devices): array
    {
        $supportedOs = array_values(array_filter(array_map('strval', is_array($policy['supported_os'] ?? null) ? $policy['supported_os'] : [])));
        $supportedModels = array_values(array_filter(array_map('strval', is_array($policy['supported_models'] ?? null) ? $policy['supported_models'] : [])));
        $maxParallel = isset($policy['max_parallel_hosts']) && is_numeric($policy['max_parallel_hosts'])
            ? (int) $policy['max_parallel_hosts']
            : null;

        $incompatible = [];
        foreach ($devices as $dev) {
            $os = trim((string) ($dev['os'] ?? ''));
            $hw = trim((string) ($dev['hardware'] ?? ''));
            $reasons = [];

            if ($supportedOs !== []) {
                if ($os === '' || ! self::matchesAnyPattern($os, $supportedOs, false)) {
                    $reasons[] = "OS '".($os !== '' ? $os : 'unknown')."' not in [".implode(', ', $supportedOs).']';
                }
            }
            if ($supportedModels !== []) {
                if ($hw === '' || ! self::matchesAnyPattern($hw, $supportedModels, true)) {
                    $reasons[] = "model '".($hw !== '' ? $hw : 'unknown')."' not in [".implode(', ', $supportedModels).']';
                }
            }

            if ($reasons !== []) {
                $incompatible[] = [
                    'device_id' => (int) ($dev['device_id'] ?? 0),
                    'hostname' => (string) ($dev['hostname'] ?? 'unknown'),
                    'os' => $os,
                    'hardware' => $hw,
                    'reason' => implode('; ', $reasons),
                ];
            }
        }

        $exceedsMax = $maxParallel !== null && count($devices) > $maxParallel;

        return [
            'compatible' => $incompatible === [] && ! $exceedsMax,
            'incompatible' => $incompatible,
            'exceedsMaxParallel' => $exceedsMax,
            'maxParallelHosts' => $maxParallel,
        ];
    }

    public static function normalizeRisk(string $raw, bool $strict = false): string
    {
        $norm = strtolower(str_replace(['-', ' '], '_', trim($raw)));
        if (in_array($norm, self::RISK_LEVELS, true)) {
            return $norm;
        }
        if ($strict) {
            throw new InvalidArgumentException('Risk level must be one of: read_only, low, medium, high, critical.');
        }

        return self::RISK_LOW;
    }

    /**
     * @param mixed $raw Array of patterns or comma-separated string
     * @return list<string>
     */
    private static function parsePatternList(mixed $raw, string $label): array
    {
        $items = is_array($raw)
            ? $raw
            : (is_string($raw) && trim($raw) !== '' ? explode(',', $raw) : []);

        $out = [];
        foreach ($items as $item) {
            if (! is_scalar($item)) {
                throw new InvalidArgumentException("Invalid {$label} pattern.");
            }
            $val = trim((string) $item);
            if ($val === '') {
                continue;
            }
            if (! preg_match('/\A[A-Za-z0-9._\/\*? -]{1,64}\z/', $val)) {
                throw new InvalidArgumentException("Invalid {$label} pattern: {$val}");
            }
            $out[$val] = true;
        }

        return array_keys($out);
    }

    /** @param list<string> $patterns */
    private static function matchesAnyPattern(string $value, array $patterns, bool $allowPrefix): bool
    {
        $v = strtolower(trim($value));
        foreach ($patterns as $pat) {
            $p = strtolower(trim($pat));
            if ($p === '') {
                continue;
            }
            if (str_contains($p, '*') || str_contains($p, '?')) {
                if (fnmatch($p, $v)) {
                    return true;
                }
            } elseif ($v === $p) {
                return true;
            } elseif ($allowPrefix && (str_starts_with($v, $p.' ') || str_starts_with($v, $p.'-'))) {
                return true;
            }
        }

        return false;
    }
}
