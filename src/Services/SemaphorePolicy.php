<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use InvalidArgumentException;

/**
 * Input validation, template allowlisting, target safety, and confirmation rules.
 */
final class SemaphorePolicy
{
    /**
     * Parse the template allowlist into three distinct states:
     * - `unrestricted`: config string is empty (explicitly unrestricted)
     * - `allowlist`: every token is a valid positive integer ID
     * - `invalid`: any malformed token or empty-after-splitting -> MUST FAIL CLOSED
     *
     * @return array{mode:'unrestricted'|'allowlist'|'invalid',ids:list<int>}
     */
    public static function parseTemplateAllowlist(?string $raw = null): array
    {
        $source = $raw ?? (string) config('semaphore.allowed_templates', '');
        if (trim($source) === '') {
            return ['mode' => 'unrestricted', 'ids' => []];
        }
        $ids = [];
        foreach (explode(',', $source) as $part) {
            $part = trim($part);
            if ($part === '' || ! ctype_digit($part) || (int) $part <= 0) {
                return ['mode' => 'invalid', 'ids' => []];
            }
            $ids[(int) $part] = true;
        }
        if ($ids === []) {
            return ['mode' => 'invalid', 'ids' => []];
        }

        return ['mode' => 'allowlist', 'ids' => array_keys($ids)];
    }

    /** @return list<int> */
    public static function allowedTemplateIds(?string $raw = null): array
    {
        return self::parseTemplateAllowlist($raw)['ids'];
    }

    public static function isTemplateAllowed(int $templateId, ?string $raw = null): bool
    {
        if ($templateId <= 0) {
            return false;
        }
        $parsed = self::parseTemplateAllowlist($raw);
        if ($parsed['mode'] === 'invalid') {
            return false;
        }

        return $parsed['mode'] === 'unrestricted' || in_array($templateId, $parsed['ids'], true);
    }

    /**
     * Dry-run (`--check`) is NOT guaranteed read-only in Ansible because tasks can set
     * `check_mode: no`. Only templates explicitly reviewed and listed in
     * `SEMAPHORE_SAFE_DRY_RUN_TEMPLATES` may bypass disruptive confirmation and
     * maintenance requirements during a dry run. Malformed entries fail closed.
     */
    public static function isDryRunBypassAllowed(int $templateId, ?string $raw = null): bool
    {
        if ($templateId <= 0) {
            return false;
        }
        $list = $raw ?? (string) config('semaphore.safe_dry_run_templates', '');
        $parsed = self::parseTemplateAllowlist($list);
        if ($parsed['mode'] !== 'allowlist') {
            return false;
        }

        return in_array($templateId, $parsed['ids'], true);
    }

    /**
     * Strictly validate `selected_device_ids` so malformed scalar or partial input
     * returns HTTP 422 instead of silently widening a group run to all hosts.
     *
     * @return ?list<int> Null only when $raw is null and $required is false.
     */
    public static function parseSelectedDeviceIds(mixed $raw, bool $required = false): ?array
    {
        if ($raw === null) {
            if ($required) {
                throw new InvalidArgumentException('Select at least one target device.');
            }

            return null;
        }
        if (! is_array($raw)) {
            throw new InvalidArgumentException('selected_device_ids must be an array of positive device IDs.');
        }
        if ($raw === []) {
            throw new InvalidArgumentException('Select at least one target device.');
        }

        $ids = [];
        foreach ($raw as $item) {
            if (is_bool($item) || ! is_scalar($item) || ! ctype_digit((string) $item) || (int) $item <= 0) {
                throw new InvalidArgumentException('selected_device_ids contains an invalid device ID.');
            }
            $ids[(int) $item] = true;
        }

        return array_keys($ids);
    }

    public static function requiresTypedConfirmation(string $templateName, ?string $rawKeywords = null): bool
    {
        $source = $rawKeywords ?? (string) config('semaphore.confirm_keywords', 'upgrade,firmware,reboot,reload,reset,wipe,factory');
        $lower = strtolower($templateName);
        foreach (explode(',', $source) as $kw) {
            $kw = strtolower(trim($kw));
            if ($kw !== '' && str_contains($lower, $kw)) {
                return true;
            }
        }

        return false;
    }

    private const RESERVED_ANSIBLE_HOSTS = [
        'all' => true,
        'ungrouped' => true,
        'localhost' => true,
        '127.0.0.1' => true,
        '::1' => true,
        '0.0.0.0' => true,
        '::' => true,
    ];

    /**
     * Strictly validate a single Ansible inventory host/IP for --limit.
     * Rejects reserved Ansible inventory identifiers (`all`, `ungrouped`, `localhost`),
     * host-pattern metacharacters (`:`, `*`, `?`, `[`, `]`, `~`, `!`, `&`, `,`), and loopback IPs.
     * IPv6 literals are validated and canonicalized separately so colons cannot be abused for patterns.
     */
    public static function validateTargetHost(mixed $value): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException('Target host must be a string.');
        }
        $trimmed = trim($value);
        if ($trimmed === '' || strlen($trimmed) > 253 || str_starts_with($trimmed, '-')) {
            throw new InvalidArgumentException('Invalid target host name.');
        }
        if (isset(self::RESERVED_ANSIBLE_HOSTS[strtolower($trimmed)])) {
            throw new InvalidArgumentException("Reserved Ansible inventory identifier is not allowed as a target: {$trimmed}");
        }

        if (str_contains($trimmed, ':')) {
            if (filter_var($trimmed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new InvalidArgumentException('Target host contains disallowed colon pattern characters.');
            }
            $packed = @inet_pton($trimmed);
            $canonical = $packed !== false ? (string) @inet_ntop($packed) : $trimmed;
            if (isset(self::RESERVED_ANSIBLE_HOSTS[strtolower($canonical)])) {
                throw new InvalidArgumentException("Reserved IPv6 address is not allowed as a target: {$trimmed}");
            }

            return $canonical;
        }

        if (! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,252}\z/', $trimmed)) {
            throw new InvalidArgumentException('Target host contains disallowed characters.');
        }
        if (filter_var($trimmed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($trimmed, '127.')) {
            throw new InvalidArgumentException("Loopback IPv4 address is not allowed as a target: {$trimmed}");
        }

        return $trimmed;
    }

    /**
     * Build a deduplicated, bounded, comma-separated Ansible --limit string
     * and verify exact 1-to-1 host matching with no pattern expansion.
     * @param list<string> $hosts
     */
    public static function buildLimit(array $hosts, ?int $maxHosts = null): string
    {
        $limit = max(1, min(200, $maxHosts ?? (int) config('semaphore.max_group_hosts', 50)));
        $valid = [];
        foreach ($hosts as $host) {
            $clean = self::validateTargetHost($host);
            $valid[$clean] = true;
            if (count($valid) > $limit) {
                throw new InvalidArgumentException("Target host count exceeds the configured limit of {$limit}.");
            }
        }
        if ($valid === []) {
            throw new InvalidArgumentException('At least one valid target host is required.');
        }

        $hostList = array_keys($valid);
        $joined = implode(',', $hostList);
        if (explode(',', $joined) !== $hostList) {
            throw new InvalidArgumentException('Constructed Ansible limit did not match authorized target list.');
        }

        return $joined;
    }

    /** Resolve the Ansible target string for a LibreNMS Device model/object. */
    public static function deviceTarget(object $device, ?string $targetField = null): ?string
    {
        $mode = $targetField ?? (string) config('semaphore.target_field', 'hostname');
        $candidate = null;
        if ($mode === 'ip') {
            $candidate = self::deviceIp($device);
        }
        if ($candidate === null || $candidate === '') {
            $candidate = trim((string) ($device->hostname ?? ''));
        }
        if ($candidate === '') {
            return null;
        }
        try {
            return self::validateTargetHost($candidate);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** Decode LibreNMS Device->ip (binary inet_pton or string IP) to canonical string. */
    public static function deviceIp(object $device): ?string
    {
        $raw = $device->ip ?? null;
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        if (filter_var($raw, FILTER_VALIDATE_IP)) {
            return $raw;
        }
        if (strlen($raw) === 4 || strlen($raw) === 16) {
            $decoded = @inet_ntop($raw);
            if (is_string($decoded) && filter_var($decoded, FILTER_VALIDATE_IP)) {
                return $decoded;
            }
        }

        return null;
    }

    public static function sanitizeMessage(string $username, ?string $note = null, ?string $scopeLabel = null): string
    {
        $cleanUser = preg_replace('/[^A-Za-z0-9._@-]/', '', trim($username)) ?: 'unknown';
        $prefix = '[LibreNMS:'.$cleanUser.']';
        if ($scopeLabel !== null && trim($scopeLabel) !== '') {
            $cleanScope = preg_replace('/[\x00-\x1F\x7F]+/', ' ', trim($scopeLabel));
            $prefix .= ' '.substr($cleanScope, 0, 60);
        }
        $cleanNote = $note !== null ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $note)) : '';
        $full = $cleanNote !== '' ? ($prefix.' — '.$cleanNote) : $prefix;

        return strlen($full) > 200 ? substr($full, 0, 197).'...' : $full;
    }

    /** Remove ANSI CSI/OSC escape sequences for safe terminal display. */
    public static function stripAnsi(string $text): string
    {
        $cleaned = preg_replace('/\x1B\[[0-?]*[ -\/]*[@-~]|\x1B\][^\x07]*\x07/', '', $text);

        return is_string($cleaned) ? $cleaned : $text;
    }

    public static function isTerminalStatus(string $status): bool
    {
        return in_array(strtolower(trim($status)), ['success', 'error', 'stopped', 'failed'], true);
    }

    /** Slugify a LibreNMS Device Group or OS name into a safe Ansible group identifier. */
    public static function ansibleGroupSlug(string $name): string
    {
        $slug = strtolower(trim($name));
        $slug = (string) preg_replace('/[^a-z0-9]+/', '_', $slug);
        $slug = trim($slug, '_');

        return $slug !== '' ? substr($slug, 0, 64) : 'unnamed';
    }

    /**
     * Parse configured Semaphore project IDs (supports "1", "1,2,3", or "auto" -> []).
     * @return list<int>
     */
    public static function configuredProjectIds(?string $raw = null): array
    {
        $source = trim((string) ($raw ?? config('semaphore.project_id', '0')));
        if ($source === '' || strtolower($source) === 'auto') {
            return [];
        }
        $ids = [];
        foreach (explode(',', $source) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part) && (int) $part > 0) {
                $ids[(int) $part] = true;
            }
        }

        return array_keys($ids);
    }

    public static function isAutoProjects(?string $raw = null): bool
    {
        return strtolower(trim((string) ($raw ?? config('semaphore.project_id', '0')))) === 'auto';
    }

    public static function isProjectAllowed(int $projectId, ?string $raw = null): bool
    {
        if ($projectId <= 0) {
            return false;
        }
        if (self::isAutoProjects($raw)) {
            return true;
        }

        return in_array($projectId, self::configuredProjectIds($raw), true);
    }

    /** Validate comma-separated Ansible --tags / --skip-tags values. */
    public static function validateTags(mixed $raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }
        if (! is_string($raw)) {
            throw new InvalidArgumentException('Tags must be a comma-separated string.');
        }
        $tags = [];
        foreach (explode(',', $raw) as $part) {
            $tag = trim($part);
            if ($tag === '') {
                continue;
            }
            if (! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $tag)) {
                throw new InvalidArgumentException("Invalid Ansible tag: {$tag}");
            }
            $tags[$tag] = true;
            if (count($tags) > 12) {
                throw new InvalidArgumentException('Too many Ansible tags (maximum 12).');
            }
        }

        return implode(',', array_keys($tags));
    }

    /** Validate an optional Git branch override name. */
    public static function validateGitBranch(mixed $raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }
        if (! is_string($raw)) {
            throw new InvalidArgumentException('Git branch must be a string.');
        }
        $branch = trim($raw);
        if ($branch === '') {
            return '';
        }
        if (strlen($branch) > 120 || str_starts_with($branch, '-') || str_contains($branch, '..')
            || ! preg_match('/\A[A-Za-z0-9._\/-]+\z/', $branch)) {
            throw new InvalidArgumentException('Invalid Git branch name.');
        }

        return $branch;
    }

    /**
     * Validate user-submitted survey variable values against a template's survey_vars schema.
     * Unknown keys are silently ignored so arbitrary extra-vars cannot be injected.
     *
     * @param list<array{name:string,title:string,type:string,required:bool,values:list<array{name:string,value:string}>}> $defs
     * @param array<string,mixed> $input
     * @return array<string,string|int>
     */
    public static function validateSurveyVars(array $defs, array $input): array
    {
        $clean = [];
        foreach ($defs as $def) {
            $name = $def['name'];
            $title = $def['title'] !== '' ? $def['title'] : $name;
            $type = strtolower($def['type']);
            $required = ! empty($def['required']);
            $raw = $input[$name] ?? null;

            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                if ($required) {
                    throw new InvalidArgumentException("Survey field '{$title}' is required.");
                }
                continue;
            }
            if (! is_scalar($raw)) {
                throw new InvalidArgumentException("Invalid value for survey field '{$title}'.");
            }
            $val = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $raw));
            if (strlen($val) > 500) {
                throw new InvalidArgumentException("Survey field '{$title}' exceeds 500 characters.");
            }
            if ($type === 'int' || $type === 'integer') {
                if (! preg_match('/\A-?[0-9]{1,12}\z/', $val)) {
                    throw new InvalidArgumentException("Survey field '{$title}' must be an integer.");
                }
                $clean[$name] = (int) $val;
            } elseif ($type === 'enum' && $def['values'] !== []) {
                $allowed = array_map(static fn (array $v): string => (string) $v['value'], $def['values']);
                if (! in_array($val, $allowed, true)) {
                    throw new InvalidArgumentException("Invalid choice for survey field '{$title}'.");
                }
                $clean[$name] = $val;
            } else {
                $clean[$name] = $val;
            }
        }

        return $clean;
    }

    /** Heuristic check whether a template matches a LibreNMS device OS (for UI highlighting). */
    public static function templateMatchesOs(array $template, string $deviceOs): bool
    {
        $os = strtolower(trim($deviceOs));
        if ($os === '' || $os === 'generic' || $os === 'unknown') {
            return false;
        }
        $aliases = [
            'routeros' => ['routeros', 'mikrotik'],
            'aos' => ['alcatel', 'omniswitch', 'aos'],
            'aos7' => ['alcatel', 'omniswitch', 'aos'],
            'aos8' => ['alcatel', 'omniswitch', 'aos'],
            'ios' => ['cisco', 'ios'],
            'iosxe' => ['cisco', 'iosxe', 'ios'],
            'nxos' => ['cisco', 'nxos', 'nexus'],
            'eos' => ['arista', 'eos'],
            'junos' => ['juniper', 'junos'],
            'procurve' => ['aruba', 'procurve', 'hp'],
            'arubaos-cx' => ['aruba', 'aoscx'],
            'fortigate' => ['fortigate', 'fortinet', 'fortios'],
            'linux' => ['linux', 'ubuntu', 'debian', 'rhel'],
        ];
        $keywords = $aliases[$os] ?? [$os];
        $haystack = strtolower(
            (string) ($template['name'] ?? '').' '.
            (string) ($template['description'] ?? '').' '.
            (string) ($template['playbook'] ?? '')
        );
        foreach ($keywords as $kw) {
            if ($kw !== '' && str_contains($haystack, $kw)) {
                return true;
            }
        }

        return false;
    }

    /** Validate LibreNMS maintenance window duration in minutes (0 = disabled). */
    public static function validateMaintenanceMinutes(mixed $raw): int
    {
        if ($raw === null || $raw === '' || $raw === false) {
            return 0;
        }
        $mins = is_scalar($raw) && ctype_digit((string) $raw) ? (int) $raw : 0;

        return in_array($mins, [0, 15, 30, 60, 120], true) ? $mins : 0;
    }

    /** Validate a 5-field (or 6-field) cron expression for Semaphore schedules. */
    public static function validateCron(mixed $raw): string
    {
        if (! is_string($raw)) {
            throw new InvalidArgumentException('Cron expression must be a string.');
        }
        $cron = trim((string) preg_replace('/\s+/', ' ', $raw));
        $parts = $cron !== '' ? explode(' ', $cron) : [];
        if (count($parts) < 5 || count($parts) > 6 || strlen($cron) > 80) {
            throw new InvalidArgumentException('Cron expression must have 5 fields (e.g. "0 2 * * *").');
        }
        foreach ($parts as $field) {
            if (! preg_match('/\A[0-9*,\/-]+\z/', $field)) {
                throw new InvalidArgumentException("Invalid cron field: {$field}");
            }
        }

        return $cron;
    }

    public static function validateScheduleName(mixed $raw): string
    {
        if (! is_string($raw)) {
            throw new InvalidArgumentException('Schedule name is required.');
        }
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw));
        if ($name === '' || strlen($name) > 100) {
            throw new InvalidArgumentException('Schedule name must be 1–100 characters.');
        }

        return $name;
    }

    /**
     * Produce a human-readable summary and next UTC run preview for a 5-field cron expression.
     *
     * @return array{summary:string,nextRun:?string,nextIn:?string}
     */
    public static function describeCron(string $cron, ?int $nowTs = null): array
    {
        $expr = trim((string) preg_replace('/\s+/', ' ', $cron));
        $parts = explode(' ', $expr);
        if (count($parts) !== 5) {
            return ['summary' => $expr !== '' ? $expr : 'Invalid cron', 'nextRun' => null, 'nextIn' => null];
        }
        [$min, $hour, $dom, $mon, $dow] = $parts;

        $dowNames = [0 => 'Sun', 1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $summary = "Cron: {$expr}";
        if (preg_match('/\A\*\/(\d+)\z/', $min, $m) && $hour === '*' && $dom === '*' && $mon === '*' && $dow === '*') {
            $summary = "Every {$m[1]} minutes";
        } elseif ($min === '0' && preg_match('/\A\*\/(\d+)\z/', $hour, $m) && $dom === '*' && $mon === '*' && $dow === '*') {
            $summary = "Every {$m[1]} hours";
        } elseif (ctype_digit($min) && $hour === '*' && $dom === '*' && $mon === '*' && $dow === '*') {
            $summary = sprintf('Hourly at :%02d UTC', (int) $min);
        } elseif (ctype_digit($min) && ctype_digit($hour) && $dom === '*' && $mon === '*' && $dow === '*') {
            $summary = sprintf('Daily at %02d:%02d UTC', (int) $hour, (int) $min);
        } elseif (ctype_digit($min) && ctype_digit($hour) && $dom === '*' && $mon === '*' && $dow === '1-5') {
            $summary = sprintf('Weekdays at %02d:%02d UTC', (int) $hour, (int) $min);
        } elseif (ctype_digit($min) && ctype_digit($hour) && $dom === '*' && $mon === '*' && ctype_digit($dow) && isset($dowNames[(int) $dow])) {
            $summary = sprintf('Weekly on %s at %02d:%02d UTC', $dowNames[(int) $dow], (int) $hour, (int) $min);
        } elseif (ctype_digit($min) && ctype_digit($hour) && ctype_digit($dom) && $mon === '*' && $dow === '*') {
            $summary = sprintf('Monthly on day %d at %02d:%02d UTC', (int) $dom, (int) $hour, (int) $min);
        }

        $minSet = self::expandCronField($min, 0, 59);
        $hourSet = self::expandCronField($hour, 0, 23);
        $domSet = self::expandCronField($dom, 1, 31);
        $monSet = self::expandCronField($mon, 1, 12);
        $dowSet = self::expandCronField($dow, 0, 7);
        if ($dowSet !== null && isset($dowSet[7])) {
            $dowSet[0] = true;
            unset($dowSet[7]);
        }
        if ($minSet === null || $hourSet === null || $domSet === null || $monSet === null || $dowSet === null) {
            return ['summary' => $summary, 'nextRun' => null, 'nextIn' => null];
        }

        $now = $nowTs ?? time();
        $cursor = ((int) floor($now / 60) + 1) * 60;
        $limit = $cursor + (31 * 86400);
        while ($cursor <= $limit) {
            $mo = (int) gmdate('n', $cursor);
            if (! isset($monSet[$mo])) {
                $cursor += 86400;
                $cursor -= $cursor % 86400;
                continue;
            }
            $d = (int) gmdate('j', $cursor);
            $w = (int) gmdate('w', $cursor);
            if (! isset($domSet[$d]) || ! isset($dowSet[$w])) {
                $cursor += 86400;
                $cursor -= $cursor % 86400;
                continue;
            }
            $h = (int) gmdate('G', $cursor);
            if (! isset($hourSet[$h])) {
                $cursor += 3600;
                $cursor -= $cursor % 3600;
                continue;
            }
            $mi = (int) gmdate('i', $cursor);
            if (isset($minSet[$mi])) {
                $diff = max(60, $cursor - $now);
                $days = intdiv($diff, 86400);
                $hrs = intdiv($diff % 86400, 3600);
                $mins = intdiv($diff % 3600, 60);
                $in = $days > 0
                    ? "in {$days}d {$hrs}h"
                    : ($hrs > 0 ? "in {$hrs}h {$mins}m" : "in {$mins}m");

                return [
                    'summary' => $summary,
                    'nextRun' => gmdate('Y-m-d H:i', $cursor).' UTC',
                    'nextIn' => $in,
                ];
            }
            $cursor += 60;
        }

        return ['summary' => $summary, 'nextRun' => null, 'nextIn' => null];
    }

    /** @return ?array<int,true> */
    private static function expandCronField(string $field, int $min, int $max): ?array
    {
        $set = [];
        foreach (explode(',', $field) as $part) {
            $part = trim($part);
            if ($part === '') {
                return null;
            }
            $step = 1;
            if (str_contains($part, '/')) {
                [$range, $stepStr] = explode('/', $part, 2);
                if (! ctype_digit($stepStr) || (int) $stepStr <= 0) {
                    return null;
                }
                $step = (int) $stepStr;
            } else {
                $range = $part;
            }
            if ($range === '*') {
                $start = $min;
                $end = $max;
            } elseif (str_contains($range, '-')) {
                [$s, $e] = explode('-', $range, 2);
                if (! ctype_digit($s) || ! ctype_digit($e)) {
                    return null;
                }
                $start = (int) $s;
                $end = (int) $e;
            } elseif (ctype_digit($range)) {
                $start = (int) $range;
                $end = str_contains($part, '/') ? $max : $start;
            } else {
                return null;
            }
            if ($start < $min || $end > $max || $start > $end) {
                return null;
            }
            for ($v = $start; $v <= $end; $v += $step) {
                $set[$v] = true;
            }
        }

        return $set !== [] ? $set : null;
    }
}
