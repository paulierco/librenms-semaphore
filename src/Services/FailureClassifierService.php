<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

/**
 * Automatic Failure Classification Service (Section 2.2 #11):
 * Groups recurring automation & validation failures into 8 actionable categories
 * instead of forcing engineers to read hundreds of raw Ansible logs.
 */
final class FailureClassifierService
{
    public const CAT_DEVICE_UNAVAILABLE = 'device_unavailable';
    public const CAT_AUTH_FAILURE = 'authentication_failure';
    public const CAT_UNSUPPORTED_VERSION = 'unsupported_version';
    public const CAT_INSUFFICIENT_STORAGE = 'insufficient_storage';
    public const CAT_UNEXPECTED_CONFIG = 'unexpected_configuration';
    public const CAT_TIMEOUT = 'timeout';
    public const CAT_POST_VALIDATION = 'post_validation_failure';
    public const CAT_DEPENDENCY_UNAVAILABLE = 'dependency_unavailable';

    public const LABELS = [
        self::CAT_DEVICE_UNAVAILABLE => 'Device unavailable',
        self::CAT_AUTH_FAILURE => 'Authentication failure',
        self::CAT_UNSUPPORTED_VERSION => 'Unsupported version',
        self::CAT_INSUFFICIENT_STORAGE => 'Insufficient storage',
        self::CAT_UNEXPECTED_CONFIG => 'Unexpected configuration',
        self::CAT_TIMEOUT => 'Timeout',
        self::CAT_POST_VALIDATION => 'Post-validation failure',
        self::CAT_DEPENDENCY_UNAVAILABLE => 'Dependency unavailable',
    ];

    /**
     * Classify a single failure message / log snippet / status into a canonical category.
     *
     * @return array{category:string,label:string}
     */
    public static function classify(string $message, string $status = ''): array
    {
        $text = strtolower(trim($message.' '.$status));

        if (preg_match('/(post-?flight|validation_failed|validation_unavailable|fresh_poll|lldp|lacp|stack_members|error spike)/', $text)) {
            return self::pack(self::CAT_POST_VALIDATION);
        }
        if (preg_match('/(oxidized|servicenow|nautobot|locking service|database|run record|503|service unavailable|dependency)/', $text)) {
            return self::pack(self::CAT_DEPENDENCY_UNAVAILABLE);
        }
        if (preg_match('/(no space left|insufficient storage|flash full|disk full|storage.*free)/', $text)) {
            return self::pack(self::CAT_INSUFFICIENT_STORAGE);
        }
        if (preg_match('/(permission denied|authentication fail|auth fail|invalid credentials|tacacs|radius.*reject|401|403)/', $text)) {
            return self::pack(self::CAT_AUTH_FAILURE);
        }
        if (preg_match('/(unsupported|incompatible|prohibited version|bootloader|os mismatch)/', $text)) {
            return self::pack(self::CAT_UNSUPPORTED_VERSION);
        }
        if (preg_match('/(timed? ?out|ambiguous_timeout|command timeout|deadline exceeded|504)/', $text)) {
            return self::pack(self::CAT_TIMEOUT);
        }
        if (preg_match('/(unreachable|connection refused|no route to host|host is down|snmp.*down|network is unreachable)/', $text)) {
            return self::pack(self::CAT_DEVICE_UNAVAILABLE);
        }

        return self::pack(self::CAT_UNEXPECTED_CONFIG);
    }

    /**
     * Group a list of failure records by category with counts.
     *
     * @param list<array{message?:string,error?:string,status?:string,hostname?:string}> $failures
     * @return list<array{category:string,label:string,count:int,examples:list<string>}>
     */
    public static function summarize(array $failures): array
    {
        $groups = [];
        foreach ($failures as $f) {
            $msg = (string) ($f['message'] ?? $f['error'] ?? '');
            $st = (string) ($f['status'] ?? '');
            $c = self::classify($msg, $st);
            $cat = $c['category'];
            if (! isset($groups[$cat])) {
                $groups[$cat] = ['category' => $cat, 'label' => $c['label'], 'count' => 0, 'examples' => []];
            }
            $groups[$cat]['count']++;
            if (count($groups[$cat]['examples']) < 5) {
                $host = trim((string) ($f['hostname'] ?? ''));
                $groups[$cat]['examples'][] = $host !== '' ? "{$host}: ".substr($msg ?: $st, 0, 120) : substr($msg ?: $st, 0, 120);
            }
        }
        usort($groups, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return array_values($groups);
    }

    /** @return array{category:string,label:string} */
    private static function pack(string $cat): array
    {
        return ['category' => $cat, 'label' => self::LABELS[$cat] ?? $cat];
    }
}
