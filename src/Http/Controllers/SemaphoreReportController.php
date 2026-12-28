<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use Throwable;

/**
 * Proxy read-only runner report/log/baseline files into the LibreNMS plugin.
 * Runner files are served by the authenticated, read-only reports API on the
 * Semaphore runner host; the token never reaches the browser.
 */
class SemaphoreReportController
{
    /** @return array{url:string,token:string,timeout:int}|null */
    private function apiConfig(): ?array
    {
        $url = rtrim(trim((string) config('semaphore.reports_api_url', '')), '/');
        if ($url === '') {
            $host = parse_url(trim((string) config('semaphore.url', '')), PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $port = max(1, min(65535, (int) config('semaphore.reports_api_port', 8767)));
                $url = 'http://'.$host.':'.$port;
            }
        }
        $token = trim((string) config('semaphore.reports_api_token', ''));
        if ($url === '' || $token === '') {
            return null;
        }

        return [
            'url' => $url,
            'token' => $token,
            'timeout' => max(2, min(30, (int) config('semaphore.reports_api_timeout_seconds', 10))),
        ];
    }

    private function requestedProject(Request $request): ?int
    {
        $raw = $request->input('project_id', $request->query('project'));
        if (is_scalar($raw) && ctype_digit((string) $raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return null;
    }

    /** @return list<string> */
    private function taskHosts(int $projectId, int $taskId, RunRecordStore $runs): array
    {
        $record = $runs->findByTask($projectId, $taskId);
        $ids = is_array($record['device_ids'] ?? null) ? array_values(array_map('intval', $record['device_ids'])) : [];
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }

        return Device::query()
            ->whereIn('device_id', $ids)
            ->orderBy('hostname')
            ->pluck('hostname')
            ->map(static fn ($host): string => trim((string) $host))
            ->filter(static fn (string $host): bool => $host !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,253}$/', $host) === 1)
            ->unique()
            ->values()
            ->all();
    }

    /** @param list<string> $hosts */
    private function fileBelongsToHosts(string $file, array $hosts): bool
    {
        if ($file === '' || basename($file) !== $file || str_contains($file, '/') || str_contains($file, '\\')) {
            return false;
        }
        foreach ($hosts as $host) {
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

    public function reports(int $task, Request $request, TaskService $service, TaskAuthorizationService $taskAuth, RunRecordStore $runs): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $projectId = $service->resolveProjectId($this->requestedProject($request));
            $meta = $service->taskMetadata($task, $projectId);
            if (! $taskAuth->canViewTask($request->user(), $meta)) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to view reports for this task.'], 403);
            }
            $hosts = $this->taskHosts($projectId, $task, $runs);
            if ($hosts === []) {
                return response()->json(['ok' => false, 'error' => 'No devices are associated with this task; reports are available for tasks triggered from LibreNMS.'], 422);
            }
            $cfg = $this->apiConfig();
            if ($cfg === null) {
                return response()->json(['ok' => false, 'error' => 'Reports API is not configured on the LibreNMS server.'], 503);
            }

            $response = Http::timeout($cfg['timeout'])
                ->withHeaders(['X-Reports-Token' => $cfg['token'], 'Accept' => 'application/json'])
                ->get($cfg['url'].'/list', ['hosts' => implode(',', $hosts)]);

            if (! $response->successful()) {
                return response()->json(['ok' => false, 'error' => 'Reports API returned HTTP '.$response->status().'.'], 502);
            }
            $payload = $response->json();
            if (! is_array($payload) || empty($payload['ok'])) {
                return response()->json(['ok' => false, 'error' => 'Reports API returned an invalid response.'], 502);
            }

            $files = [];
            foreach ((array) ($payload['files'] ?? []) as $file) {
                if (! is_array($file)) {
                    continue;
                }
                $name = (string) ($file['name'] ?? '');
                if (! $this->fileBelongsToHosts($name, $hosts)) {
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

            return response()->json(['ok' => true, 'task' => $task, 'hosts' => $hosts, 'files' => $files]);
        } catch (Throwable $e) {
            try {
                Log::warning('Semaphore plugin: task report listing failed', ['task' => $task, 'exception' => get_class($e)]);
            } catch (Throwable) {
            }

            return response()->json(['ok' => false, 'error' => 'Unable to load task reports.'], 502);
        }
    }

    public function file(int $task, Request $request, TaskService $service, TaskAuthorizationService $taskAuth, RunRecordStore $runs): Response|JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $projectId = $service->resolveProjectId($this->requestedProject($request));
            $meta = $service->taskMetadata($task, $projectId);
            if (! $taskAuth->canViewTask($request->user(), $meta)) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to view reports for this task.'], 403);
            }
            $file = trim((string) $request->query('file', ''));
            $hosts = $this->taskHosts($projectId, $task, $runs);
            if (! $this->fileBelongsToHosts($file, $hosts)) {
                return response()->json(['ok' => false, 'error' => 'Report file not found for this task.'], 404);
            }
            $cfg = $this->apiConfig();
            if ($cfg === null) {
                return response()->json(['ok' => false, 'error' => 'Reports API is not configured on the LibreNMS server.'], 503);
            }

            $response = Http::timeout($cfg['timeout'])
                ->withHeaders(['X-Reports-Token' => $cfg['token']])
                ->get($cfg['url'].'/file', ['name' => $file]);

            if (! $response->successful()) {
                return response()->json(['ok' => false, 'error' => 'Report file is unavailable.'], $response->status() === 404 ? 404 : 502);
            }

            $contentType = str_ends_with(strtolower($file), '.json') ? 'application/json; charset=utf-8' : 'text/plain; charset=utf-8';
            $disposition = $request->boolean('download') ? 'attachment' : 'inline';
            $safeName = str_replace(['"', "\r", "\n"], '', basename($file));

            return response($response->body(), 200, [
                'Content-Type' => $contentType,
                'Content-Disposition' => $disposition.'; filename="'.$safeName.'"',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (Throwable $e) {
            try {
                Log::warning('Semaphore plugin: report file fetch failed', ['task' => $task, 'exception' => get_class($e)]);
            } catch (Throwable) {
            }

            return response()->json(['ok' => false, 'error' => 'Unable to load report file.'], 502);
        }
    }
}
