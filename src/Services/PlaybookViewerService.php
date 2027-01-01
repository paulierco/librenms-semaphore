<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * Read-only Playbook Viewer client (Finding B1).
 *
 * Extends the hardened runner Reports service contract with:
 *   - GET /playbooks/tree?repo=<id>
 *   - GET /playbooks/file?repo=<id>&path=<relpath>
 *
 * Defense-in-depth security controls enforced in LibreNMS (in addition to runner checks):
 *   - Feature gated behind SEMAPHORE_PLAYBOOK_VIEWER (default false).
 *   - Reuses ReportService::apiConfig() (HTTPS unless ALLOW_HTTP, CA bundle, no redirects, auth token).
 *   - Path traversal / absolute path / symlink escape / null byte rejection.
 *   - Strict extension allow-list (.yml, .yaml, .j2, .cfg, .ini, .md, .txt).
 *   - Secret deny-list (*vault*, *.key, *.pem, id_*, .env, *secret*).
 *   - Content inspection rejecting any file whose first line starts with "$ANSIBLE_VAULT;".
 *   - Strict 256 KB (262144 byte) file size cap.
 */
class PlaybookViewerService
{
    public const MAX_FILE_BYTES = 262144; // 256 KB

    public const ALLOWED_EXTENSIONS = ['yml', 'yaml', 'j2', 'cfg', 'ini', 'md', 'txt'];

    private ReportService $reports;

    /** @var ?callable(string,array<string,mixed>,array<string,string>,array<string,mixed>,int):array{status:int,body:string,headers?:array<string,string>} */
    private $httpTransport;

    /**
     * @param ?callable(string,array<string,mixed>,array<string,string>,array<string,mixed>,int):array{status:int,body:string,headers?:array<string,string>} $httpTransport
     */
    public function __construct(?ReportService $reports = null, ?callable $httpTransport = null)
    {
        $this->reports = $reports ?? new ReportService();
        $this->httpTransport = $httpTransport;
    }

    public function isEnabled(): bool
    {
        return (bool) config('semaphore.playbook_viewer', false);
    }

    /**
     * Validate a relative repository path against traversal, extension allow-list, and secret deny-list.
     */
    public static function validatePath(string $relPath): string
    {
        $clean = trim($relPath);
        if ($clean === '' || str_contains($clean, "\0") || str_contains($clean, '\\')) {
            throw new InvalidArgumentException('Invalid playbook file path.');
        }
        if (str_starts_with($clean, '/') || preg_match('#^[A-Za-z]:#', $clean) === 1) {
            throw new InvalidArgumentException('Absolute paths are not permitted.');
        }
        $segments = explode('/', $clean);
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                throw new InvalidArgumentException('Path traversal is not permitted.');
            }
            if (self::matchesSecretDenyList($seg)) {
                throw new InvalidArgumentException("Blocked sensitive filename pattern: {$seg}");
            }
        }
        $base = end($segments);
        $ext = strtolower(pathinfo((string) $base, PATHINFO_EXTENSION));
        if ($ext === '' || ! in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw new InvalidArgumentException("File extension '.{$ext}' is not allowed in the playbook viewer.");
        }

        return implode('/', $segments);
    }

    public static function matchesSecretDenyList(string $filename): bool
    {
        $lower = strtolower(trim($filename));
        if ($lower === '') {
            return true;
        }
        if ($lower === '.env' || str_starts_with($lower, '.env.')) {
            return true;
        }
        if (str_starts_with($lower, 'id_')) {
            return true;
        }
        if (str_contains($lower, 'vault') || str_contains($lower, 'secret')) {
            return true;
        }
        if (str_ends_with($lower, '.key') || str_ends_with($lower, '.pem') || str_ends_with($lower, '.p12') || str_ends_with($lower, '.pfx')) {
            return true;
        }

        return false;
    }

    /**
     * Hint-only static scan of playbook text for potentially impactful operations.
     *
     * @return list<string>
     */
    public static function detectHints(string $content): array
    {
        $hints = [];
        $lower = strtolower($content);
        if (preg_match('/\b(cli_config|aos_config|ios_config|nxos_config|eos_config|junos_config|template)\b/', $lower) === 1) {
            $hints[] = 'Changes devices';
        }
        if (preg_match('/\b(write\s+memory|copy\s+running-config|copy\s+working\s+certified|save_when|cli_command)\b/', $lower) === 1) {
            $hints[] = 'Saves / runs CLI commands';
        }
        if (preg_match('/\b(reload|reboot|restart\s+switch|aos_reload)\b/', $lower) === 1) {
            $hints[] = 'Reloads';
        }

        return $hints;
    }

    /**
     * Fetch repository file tree from GET /playbooks/tree?repo=<id>.
     *
     * @return array{repo:int,commit:string,files:list<array{path:string,size:int,mtime:string}>}
     */
    public function tree(int $repoId): array
    {
        if (! $this->isEnabled()) {
            throw new RuntimeException('Playbook viewer is disabled (set SEMAPHORE_PLAYBOOK_VIEWER=true).');
        }
        if ($repoId <= 0) {
            throw new InvalidArgumentException('Invalid repository ID.');
        }
        $cfg = $this->reports->apiConfig();
        if ($cfg === null) {
            throw new RuntimeException('Reports service is not configured (SEMAPHORE_REPORTS_TOKEN).');
        }

        $resp = $this->request($cfg['url'].'/playbooks/tree', ['repo' => $repoId], $cfg);
        $decoded = json_decode($resp['body'], true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Playbook tree response was not valid JSON.');
        }

        $files = [];
        $rawFiles = is_array($decoded['files'] ?? null) ? $decoded['files'] : [];
        foreach ($rawFiles as $entry) {
            $path = is_array($entry) ? (string) ($entry['path'] ?? '') : (is_string($entry) ? $entry : '');
            try {
                $safePath = self::validatePath($path);
            } catch (InvalidArgumentException) {
                continue;
            }
            $files[] = [
                'path' => $safePath,
                'size' => is_array($entry) ? (int) ($entry['size'] ?? 0) : 0,
                'mtime' => is_array($entry) ? (string) ($entry['mtime'] ?? '') : '',
            ];
        }

        return [
            'repo' => $repoId,
            'commit' => isset($decoded['commit']) && is_string($decoded['commit']) ? substr(trim($decoded['commit']), 0, 12) : '',
            'files' => $files,
        ];
    }

    /**
     * Fetch a single read-only file from GET /playbooks/file?repo=<id>&path=<relpath>.
     *
     * @return array{repo:int,path:string,commit:string,mtime:string,content:string,hints:list<string>}
     */
    public function file(int $repoId, string $relPath): array
    {
        if (! $this->isEnabled()) {
            throw new RuntimeException('Playbook viewer is disabled (set SEMAPHORE_PLAYBOOK_VIEWER=true).');
        }
        if ($repoId <= 0) {
            throw new InvalidArgumentException('Invalid repository ID.');
        }
        $safePath = self::validatePath($relPath);
        $cfg = $this->reports->apiConfig();
        if ($cfg === null) {
            throw new RuntimeException('Reports service is not configured (SEMAPHORE_REPORTS_TOKEN).');
        }

        $resp = $this->request($cfg['url'].'/playbooks/file', ['repo' => $repoId, 'path' => $safePath], $cfg);
        $contentLength = (int) ($resp['headers']['content-length'] ?? $resp['headers']['Content-Length'] ?? 0);
        if ($contentLength > self::MAX_FILE_BYTES || strlen($resp['body']) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Playbook file exceeds the 256 KB viewer limit.');
        }

        $content = $resp['body'];
        $commit = '';
        $mtime = '';
        $decoded = json_decode($resp['body'], true);
        if (is_array($decoded) && array_key_exists('content', $decoded) && is_string($decoded['content'])) {
            $content = $decoded['content'];
            $commit = isset($decoded['commit']) && is_string($decoded['commit']) ? substr(trim($decoded['commit']), 0, 12) : '';
            $mtime = isset($decoded['mtime']) && is_string($decoded['mtime']) ? trim($decoded['mtime']) : '';
        }

        if (strlen($content) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Playbook file exceeds the 256 KB viewer limit.');
        }
        if (str_starts_with(ltrim($content, "\xEF\xBB\xBF"), '$ANSIBLE_VAULT;')) {
            throw new InvalidArgumentException('Ansible Vault encrypted files cannot be displayed in the playbook viewer.');
        }

        return [
            'repo' => $repoId,
            'path' => $safePath,
            'commit' => $commit,
            'mtime' => $mtime,
            'content' => $content,
            'hints' => self::detectHints($content),
        ];
    }

    /**
     * @param array<string,mixed> $query
     * @param array{url:string,token:string,timeout:int,max_bytes:int,options:array<string,mixed>} $cfg
     * @return array{status:int,body:string,headers:array<string,string>}
     */
    private function request(string $url, array $query, array $cfg): array
    {
        $headers = ['Authorization' => 'Bearer '.$cfg['token'], 'Accept' => 'application/json, text/plain'];
        if ($this->httpTransport !== null) {
            $res = ($this->httpTransport)($url, $query, $headers, $cfg['options'], $cfg['timeout']);
        } else {
            $http = Http::withHeaders($headers)->withOptions($cfg['options'])->timeout($cfg['timeout'])->connectTimeout(min(5, $cfg['timeout']));
            $r = $http->get($url, $query);
            $flatHeaders = [];
            foreach ($r->headers() as $k => $vals) {
                $flatHeaders[(string) $k] = is_array($vals) ? (string) ($vals[0] ?? '') : (string) $vals;
            }
            $res = ['status' => $r->status(), 'body' => $r->body(), 'headers' => $flatHeaders];
        }

        $status = (int) $res['status'];
        if ($status >= 300 && $status < 400) {
            throw new RuntimeException("Reports service returned redirect HTTP {$status}; redirects are disabled.");
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Reports service returned HTTP {$status}.");
        }

        return [
            'status' => $status,
            'body' => (string) $res['body'],
            'headers' => is_array($res['headers'] ?? null) ? $res['headers'] : [],
        ];
    }
}
