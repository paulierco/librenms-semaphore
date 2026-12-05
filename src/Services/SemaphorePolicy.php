<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use InvalidArgumentException;

/**
 * Input validation, template allowlisting, target safety, and confirmation rules.
 */
final class SemaphorePolicy
{
    /** @return list<int> */
    public static function allowedTemplateIds(?string $raw = null): array
    {
        $source = $raw ?? (string) config('semaphore.allowed_templates', '');
        if (trim($source) === '') {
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

    public static function isTemplateAllowed(int $templateId, ?string $raw = null): bool
    {
        if ($templateId <= 0) {
            return false;
        }
        $allowed = self::allowedTemplateIds($raw);

        return $allowed === [] || in_array($templateId, $allowed, true);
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

    /**
     * Validate a single Ansible inventory host/IP for --limit.
     * Rejects whitespace, commas, quotes, wildcards, and leading dashes.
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
        if (! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,252}\z/', $trimmed)) {
            throw new InvalidArgumentException('Target host contains disallowed characters.');
        }

        return $trimmed;
    }

    /**
     * Build a deduplicated, bounded, comma-separated Ansible --limit string.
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

        return implode(',', array_keys($valid));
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
}
