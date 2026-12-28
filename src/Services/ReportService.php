<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * Hardened client for the optional read-only runner Reports API.
 *
 * Security controls:
 * - Validates base URL scheme (HTTPS required unless SEMAPHORE_ALLOW_HTTP=true) via SemaphoreClient::validatedBaseUrl().
 * - Disables HTTP redirects (`allow_redirects => false`) and rejects any 3xx response.
 * - Fails closed when SEMAPHORE_CA_BUNDLE is configured but missing or unreadable.
 * - Enforces a strict response byte-size cap (both Content-Length header and body length).
 * - Enforces a strict host-scoped filename allowlist preventing path traversal or cross-host access.
 * - Redacts sensitive text in `.txt`/`.log` reports when `semaphore.redact_logs` is enabled.
 */
class ReportService
{
    public const DEFAULT_MAX_BYTES = 5242880; // 5 MiB

    /** @var ?callable(string,array<string,mixed>,array<string,string>,array<string,mixed>,int):array{status:int,body:string,headers?:array<string,string>} */
    private $httpTransport;

    /**
     * @param ?callable(string,array<string,mixed>,array<string,string>,array<string,mixed>,int):array{status:int,body:string,headers?:array<string,string>} $httpTransport
     */
    public function __construct(?callable $httpTransport = null)
    {
        $this->httpTransport = $httpTransport;
    }

    /**
     * Resolve and validate Reports API configuration. Returns null when unconfigured (no token or URL).
     * Throws InvalidArgumentException if URL scheme or CA bundle configuration is invalid.
     *
     * @return array{url:string,token:string,timeout:int,max_bytes:int,options:array<string,mixed>}|null
     */
    public function apiConfig(): ?array
    {
        $token = trim((string) config('semaphore.reports_api_token', ''));
        if ($token === '') {
            return null;
        }

        $allowHttp = (bool) config('semaphore.allow_http', false);
        $rawUrl = rtrim(trim((string) config('semaphore.reports_api_url', '')), '/');
        if ($rawUrl === '') {
            $semUrl = trim((string) config('semaphore.url', ''));
            $host = parse_url($semUrl, PHP_URL_HOST);
            if (! is_string($host) || $host === '') {
                return null;
            }
            $scheme = strtolower((string) (parse_url($semUrl, PHP_URL_SCHEME) ?: 'https'));
            if ($scheme !== 'http' && $scheme !== 'https') {
                $scheme = 'https';
            }
            $port = max(1, min(65535, (int) config('semaphore.reports_api_port', 8767)));
            $rawUrl = "{$scheme}://{$host}:{$port}";
        }

        $validatedUrl = SemaphoreClient::validatedBaseUrl($rawUrl, $allowHttp);

        $options = ['allow_redirects' => false];
        $caBundle = trim((string) config('semaphore.ca_bundle', ''));
        if ($caBundle !== '') {
            if (! is_readable($caBundle)) {
                throw new InvalidArgumentException("Configured SEMAPHORE_CA_BUNDLE is missing or unreadable: {$caBundle}");
            }
            $options['verify'] = $caBundle;
        }

        $maxBytes = max(65536, min(26214400, (int) config('semaphore.reports_api_max_bytes', self::DEFAULT_MAX_BYTES)));

        return [
            'url' => $validatedUrl,
            'token' => $token,
            'timeout' => max(2, min(30, (int) config('semaphore.reports_api_timeout_seconds', 10))),
            'max_bytes' => $maxBytes,
            'options' => $options,
        ];
    }

    /**
     * Strict host-scoped filename allowlist preventing traversal or cross-host downloads.
     *
     * @param list<string> $hosts
     */
    public static function fileBelongsToHosts(string $file, array $hosts): bool
    {
        if ($file === '' || str_contains($file, "\0") || basename($file) !== $file || str_contains($file, '/') || str_contains($file, '\\')) {
            return false;
        }
        foreach ($hosts as $host) {
            if ($host === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,253}$/', $host) !== 1) {
                continue;
            }
            $allowed = [
                "{$host}.txt",
                "{$host}_aos6_upgrade_progress.log",
                "{$host}_upgrade_progress.log",
                "{$host}_aos6_transcript.log",
                ".pre_aos6_{$host}.json",
                ".pre_{$host}.json",
            ];
            if (in_array($file, $allowed, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * List allowed report files for the given hosts.
     *
     * @param list<string> $hosts
     * @return list<array{host:string,name:string,kind:string,size:int,mtime:int}>
     */
    public function listFiles(array $hosts): array
    {
        $cfg = $this->apiConfig();
        if ($cfg === null) {
            throw new RuntimeException('Reports API is not configured on the LibreNMS server.', 503);
        }

        $resp = $this->sendGet(
            $cfg['url'].'/list',
            ['hosts' => implode(',', $hosts)],
            ['X-Reports-Token' => $cfg['token'], 'Accept' => 'application/json'],
            $cfg['options'],
            $cfg['timeout'],
            $cfg['max_bytes']
        );

        if ($resp['status'] >= 300 && $resp['status'] < 400) {
            throw new RuntimeException('Reports API attempted an HTTP redirect (blocked for security).', 502);
        }
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            throw new RuntimeException('Reports API returned HTTP '.$resp['status'].'.', 502);
        }

        $payload = json_decode($resp['body'], true);
        if (! is_array($payload) || empty($payload['ok'])) {
            throw new RuntimeException('Reports API returned an invalid response.', 502);
        }

        $files = [];
        foreach ((array) ($payload['files'] ?? []) as $file) {
            if (! is_array($file)) {
                continue;
            }
            $name = (string) ($file['name'] ?? '');
            if (! self::fileBelongsToHosts($name, $hosts)) {
                continue;
            }
            $files[] = [
                'host' => (string) ($file['host'] ?? ''),
                'name' => $name,
                'kind' => (string) ($file['kind'] ?? 'file'),
                'size' => (int) ($file['size'] ?? 0),
                'mtime' => (int) ($file['mtime'] ?? 0),
            ];
        }

        return $files;
    }

    /**
     * Fetch a single allowed report file for the given hosts.
     *
     * @param list<string> $hosts
     * @return array{body:string,contentType:string,safeName:string}
     */
    public function fetchFile(string $file, array $hosts): array
    {
        if (! self::fileBelongsToHosts($file, $hosts)) {
            throw new RuntimeException('Report file not found for this task.', 404);
        }

        $cfg = $this->apiConfig();
        if ($cfg === null) {
            throw new RuntimeException('Reports API is not configured on the LibreNMS server.', 503);
        }

        $resp = $this->sendGet(
            $cfg['url'].'/file',
            ['name' => $file],
            ['X-Reports-Token' => $cfg['token']],
            $cfg['options'],
            $cfg['timeout'],
            $cfg['max_bytes']
        );

        if ($resp['status'] >= 300 && $resp['status'] < 400) {
            throw new RuntimeException('Reports API attempted an HTTP redirect (blocked for security).', 502);
        }
        if ($resp['status'] === 404) {
            throw new RuntimeException('Report file is unavailable.', 404);
        }
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            throw new RuntimeException('Report file is unavailable.', 502);
        }

        $isJson = str_ends_with(strtolower($file), '.json');
        $body = $resp['body'];
        if (! $isJson && (bool) config('semaphore.redact_logs', true)) {
            $body = SemaphorePolicy::redactSensitiveOutput($body);
        }

        return [
            'body' => $body,
            'contentType' => $isJson ? 'application/json; charset=utf-8' : 'text/plain; charset=utf-8',
            'safeName' => str_replace(['"', "\r", "\n"], '', basename($file)),
        ];
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,string> $headers
     * @param array<string,mixed> $options
     * @return array{status:int,body:string}
     */
    private function sendGet(
        string $url,
        array $query,
        array $headers,
        array $options,
        int $timeout,
        int $maxBytes,
    ): array {
        if ($this->httpTransport !== null) {
            $res = ($this->httpTransport)($url, $query, $headers, $options, $timeout);
            $status = (int) ($res['status'] ?? 0);
            $body = (string) ($res['body'] ?? '');
            $respHeaders = array_change_key_case((array) ($res['headers'] ?? []), CASE_LOWER);
            $contentLength = isset($respHeaders['content-length']) && is_numeric($respHeaders['content-length'])
                ? (int) $respHeaders['content-length']
                : null;
        } else {
            $response = Http::timeout($timeout)
                ->connectTimeout(min(5, $timeout))
                ->withOptions($options)
                ->withHeaders($headers)
                ->get($url, $query);

            $status = $response->status();
            $clHeader = $response->header('Content-Length');
            $contentLength = is_numeric($clHeader) ? (int) $clHeader : null;
            if ($contentLength !== null && $contentLength > $maxBytes) {
                throw new RuntimeException("Report response exceeds maximum allowed size ({$maxBytes} bytes).", 413);
            }
            $body = (string) $response->body();
        }

        if ($contentLength !== null && $contentLength > $maxBytes) {
            throw new RuntimeException("Report response exceeds maximum allowed size ({$maxBytes} bytes).", 413);
        }
        if (strlen($body) > $maxBytes) {
            throw new RuntimeException("Report response exceeds maximum allowed size ({$maxBytes} bytes).", 413);
        }

        return ['status' => $status, 'body' => $body];
    }
}
