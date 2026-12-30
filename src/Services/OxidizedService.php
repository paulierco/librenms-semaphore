<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\Http;

/**
 * Oxidized Integration Service (Section 4.6):
 * Reuses LibreNMS's existing Oxidized deployment instead of building a separate
 * configuration backup engine:
 *   - Checks backup freshness before disruptive changes (Pre-flight 4.4)
 *   - Triggers on-demand pre-change and post-change Oxidized backups (/node/next)
 *   - Records baseline & post-change Oxidized Git revision OIDs on semaphore_runs
 *   - Retrieves one-click configuration diffs between revisions (/node/version/diffs)
 */
class OxidizedService
{
    /** @var ?callable(string,string,array<string,mixed>):array{status:int,body:string} */
    private $http;

    private readonly string $baseUrl;

    private readonly int $timeoutSeconds;

    /**
     * @param ?callable(string,string,array<string,mixed>):array{status:int,body:string} $http
     */
    public function __construct(?string $baseUrl = null, ?callable $http = null, int $timeoutSeconds = 5)
    {
        $resolved = trim((string) ($baseUrl ?? self::resolveConfiguredUrl()));
        $this->baseUrl = rtrim($resolved, '/');
        $this->http = $http;
        $this->timeoutSeconds = max(2, min(20, $timeoutSeconds));
    }

    public static function resolveConfiguredUrl(): string
    {
        if (function_exists('config')) {
            $explicit = trim((string) config('semaphore.oxidized_url', ''));
            if ($explicit !== '') {
                return $explicit;
            }
        }
        // Fallback to LibreNMS's native Oxidized URL if available
        if (class_exists(\App\Facades\LibrenmsConfig::class)) {
            try {
                if (\App\Facades\LibrenmsConfig::get('oxidized.enabled')) {
                    $url = trim((string) \App\Facades\LibrenmsConfig::get('oxidized.url', ''));
                    if ($url !== '') {
                        return $url;
                    }
                }
            } catch (\Throwable) {
            }
        }

        return '';
    }

    public function isEnabled(): bool
    {
        return $this->baseUrl !== '' && (bool) preg_match('/\Ahttps?:\/\//i', $this->baseUrl);
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Fetch Oxidized node status metadata (last backup status & end timestamp).
     *
     * @return ?array<string,mixed>
     */
    public function getNodeStatus(string $hostname): ?array
    {
        if (! $this->isEnabled() || trim($hostname) === '') {
            return null;
        }
        $res = $this->request('GET', '/node/show/'.rawurlencode(trim($hostname)).'?format=json');
        if ($res['status'] < 200 || $res['status'] >= 300) {
            return null;
        }
        $decoded = json_decode($res['body'], true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Evaluate whether a device has a fresh successful Oxidized configuration backup.
     *
     * @return array{fresh:bool,status:string,last_backup:?string,age_hours:?float,revision:?string}
     */
    public function checkBackupFreshness(string $hostname, int $maxAgeHours = 24, ?int $nowTs = null): array
    {
        if (! $this->isEnabled()) {
            return ['fresh' => false, 'status' => 'disabled', 'last_backup' => null, 'age_hours' => null, 'revision' => null];
        }
        $node = $this->getNodeStatus($hostname);
        if ($node === null) {
            return ['fresh' => false, 'status' => 'unavailable', 'last_backup' => null, 'age_hours' => null, 'revision' => null];
        }

        $last = is_array($node['last'] ?? null) ? $node['last'] : [];
        $status = strtolower(trim((string) ($last['status'] ?? $node['status'] ?? 'unknown')));
        $endRaw = trim((string) ($last['end'] ?? $node['time'] ?? ''));
        $oid = trim((string) ($last['oid'] ?? '')) ?: null;

        if ($status !== 'success' || $endRaw === '') {
            return ['fresh' => false, 'status' => $status ?: 'missing', 'last_backup' => $endRaw ?: null, 'age_hours' => null, 'revision' => $oid];
        }

        $ts = strtotime($endRaw);
        if ($ts === false) {
            return ['fresh' => false, 'status' => 'invalid_timestamp', 'last_backup' => $endRaw, 'age_hours' => null, 'revision' => $oid];
        }

        $now = $nowTs ?? time();
        $ageHours = round(max(0.0, ($now - $ts) / 3600.0), 1);
        $fresh = $ageHours <= max(1, $maxAgeHours);

        return [
            'fresh' => $fresh,
            'status' => $fresh ? 'fresh' : 'stale',
            'last_backup' => gmdate('c', $ts),
            'age_hours' => $ageHours,
            'revision' => $oid,
        ];
    }

    /**
     * Trigger an on-demand Oxidized backup for a device before/after an automation job.
     */
    public function triggerBackup(string $hostname, string $reason = 'LibreNMS Semaphore backup', string $username = 'librenms-semaphore'): bool
    {
        if (! $this->isEnabled() || trim($hostname) === '') {
            return false;
        }
        $res = $this->request('PUT', '/node/next/'.rawurlencode(trim($hostname)), [
            'user' => substr(trim($username), 0, 64),
            'msg' => substr(trim($reason), 0, 200),
            'from' => 'librenms-semaphore',
        ]);

        return $res['status'] >= 200 && $res['status'] < 300;
    }

    /**
     * Fetch the latest Oxidized Git revision OID + timestamp for a device.
     *
     * @return ?array{oid:string,date:string,message:string}
     */
    public function latestRevision(string $hostname): ?array
    {
        if (! $this->isEnabled() || trim($hostname) === '') {
            return null;
        }
        $res = $this->request('GET', '/node/version.json?node_full='.rawurlencode(trim($hostname)));
        if ($res['status'] < 200 || $res['status'] >= 300) {
            return null;
        }
        $decoded = json_decode($res['body'], true);
        if (! is_array($decoded) || $decoded === []) {
            return null;
        }
        $first = $decoded[0] ?? null;
        if (! is_array($first) || empty($first['oid'])) {
            return null;
        }

        return [
            'oid' => trim((string) $first['oid']),
            'date' => trim((string) ($first['date'] ?? $first['time'] ?? '')),
            'message' => trim((string) ($first['message'] ?? '')),
        ];
    }

    /**
     * Fetch a unified configuration diff between two Oxidized Git revisions.
     */
    public function getDiff(string $hostname, string $fromOid, string $toOid): ?string
    {
        $host = trim($hostname);
        $from = trim($fromOid);
        $to = trim($toOid);
        if (! $this->isEnabled() || $host === '' || $from === '' || $to === '') {
            return null;
        }
        if (! preg_match('/\A[0-9a-f]{7,40}\z/i', $from) || ! preg_match('/\A[0-9a-f]{7,40}\z/i', $to)) {
            return null;
        }
        $query = http_build_query([
            'node' => $host,
            'oid' => $to,
            'oid2' => $from,
            'format' => 'text',
        ]);
        $res = $this->request('GET', '/node/version/diffs?'.$query);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            return null;
        }

        return $res['body'];
    }

    /**
     * Count added/removed content lines in a unified diff (excluding `+++` / `---` headers).
     */
    public static function countChangedDiffLines(?string $diff): int
    {
        if ($diff === null || trim($diff) === '') {
            return 0;
        }
        $count = 0;
        foreach (preg_split('/\r\n|\r|\n/', $diff) ?: [] as $line) {
            if ($line === '' || str_starts_with($line, '+++') || str_starts_with($line, '---')) {
                continue;
            }
            if ($line[0] === '+' || $line[0] === '-') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Build a UI-safe per-hostname map of Oxidized before/after config changes
     * only when both revisions exist and differ.
     *
     * @param ?array<string,mixed> $revisions
     * @return array<string,array{before:string,after:string,changed_lines:int}>
     */
    public static function extractChangedSummary(?array $revisions): array
    {
        if (! is_array($revisions) || $revisions === []) {
            return [];
        }
        $out = [];
        foreach ($revisions as $host => $entry) {
            if (! is_string($host) || trim($host) === '' || ! is_array($entry)) {
                continue;
            }
            $before = trim((string) ($entry['before'] ?? ''));
            $after = trim((string) ($entry['after'] ?? ''));
            if ($before === '' || $after === '' || $before === $after) {
                continue;
            }
            $lines = isset($entry['changed_lines']) && is_numeric($entry['changed_lines'])
                ? max(0, (int) $entry['changed_lines'])
                : 0;
            $out[$host] = [
                'before' => $before,
                'after' => $after,
                'changed_lines' => $lines,
            ];
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{status:int,body:string}
     */
    private function request(string $method, string $path, array $payload = []): array
    {
        $url = $this->baseUrl.$path;
        if ($this->http !== null) {
            return ($this->http)($method, $url, $payload);
        }

        try {
            $req = Http::timeout($this->timeoutSeconds)->acceptJson();
            $ca = function_exists('config') ? trim((string) config('semaphore.ca_bundle', '')) : '';
            if ($ca !== '' && is_file($ca)) {
                $req = $req->withOptions(['verify' => $ca]);
            }
            $resp = match (strtoupper($method)) {
                'PUT' => $req->put($url, $payload),
                'POST' => $req->post($url, $payload),
                default => $req->get($url),
            };

            return [
                'status' => $resp->status(),
                'body' => (string) $resp->body(),
            ];
        } catch (\Throwable) {
            return ['status' => 0, 'body' => ''];
        }
    }
}
