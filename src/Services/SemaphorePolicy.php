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
}
