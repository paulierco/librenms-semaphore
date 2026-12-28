<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\ReportService;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use RuntimeException;
use Throwable;

/**
 * Proxy read-only runner report/log/baseline files into the LibreNMS plugin.
 * Runner files are served by the authenticated, read-only reports API on the
 * Semaphore runner host; the token never reaches the browser.
 */
class SemaphoreReportController
{
    private function requestedProject(Request $request): ?int
    {
        $raw = $request->input('project_id', $request->query('project'));
        if (is_scalar($raw) && ctype_digit((string) $raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return null;
    }

    /** @return list<string> */
    private function taskHosts(object $user, int $projectId, int $taskId, RunRecordStore $runs, TaskAuthorizationService $taskAuth): array
    {
        $record = $runs->findByTask($projectId, $taskId);
        $ids = is_array($record['device_ids'] ?? null) ? array_values(array_map('intval', $record['device_ids'])) : [];
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }

        $isUnrestricted = $taskAuth->isGlobalAdmin($user) || $taskAuth->hasGlobalRead($user);
        $query = Device::query()->whereIn('device_id', $ids)->orderBy('hostname');
        $hosts = [];
        foreach ($query->get(['device_id', 'hostname']) as $dev) {
            if (! $isUnrestricted && ! Gate::forUser($user)->allows('view', $dev)) {
                continue;
            }
            $host = trim((string) $dev->hostname);
            if ($host !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,253}$/', $host) === 1) {
                $hosts[$host] = true;
            }
        }

        return array_keys($hosts);
    }

    public function reports(
        int $task,
        Request $request,
        TaskService $service,
        TaskAuthorizationService $taskAuth,
        RunRecordStore $runs,
        ReportService $reports,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $user = $request->user();
            if ($user === null) {
                return response()->json(['ok' => false, 'error' => 'Unauthenticated.'], 401);
            }
            $projectId = $service->resolveProjectId($this->requestedProject($request));
            $meta = $service->taskMetadata($task, $projectId);
            if (! $taskAuth->canViewTask($user, $meta)) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to view reports for this task.'], 403);
            }
            $hosts = $this->taskHosts($user, $projectId, $task, $runs, $taskAuth);
            if ($hosts === []) {
                return response()->json(['ok' => false, 'error' => 'No authorized devices are associated with this task; reports are available for tasks triggered from LibreNMS.'], 422);
            }

            $files = $reports->listFiles($hosts);

            return response()->json(['ok' => true, 'task' => $task, 'hosts' => $hosts, 'files' => $files]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500);
        } catch (RuntimeException $e) {
            $code = in_array($e->getCode(), [404, 413, 422, 502, 503], true) ? $e->getCode() : 502;

            return response()->json(['ok' => false, 'error' => $e->getMessage()], $code);
        } catch (Throwable $e) {
            try {
                Log::warning('Semaphore plugin: task report listing failed', ['task' => $task, 'exception' => get_class($e)]);
            } catch (Throwable) {
            }

            return response()->json(['ok' => false, 'error' => 'Unable to load task reports.'], 502);
        }
    }

    public function file(
        int $task,
        Request $request,
        TaskService $service,
        TaskAuthorizationService $taskAuth,
        RunRecordStore $runs,
        ReportService $reports,
    ): Response|JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $user = $request->user();
            if ($user === null) {
                return response()->json(['ok' => false, 'error' => 'Unauthenticated.'], 401);
            }
            $projectId = $service->resolveProjectId($this->requestedProject($request));
            $meta = $service->taskMetadata($task, $projectId);
            if (! $taskAuth->canViewTask($user, $meta)) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to view reports for this task.'], 403);
            }
            $file = trim((string) $request->query('file', ''));
            $hosts = $this->taskHosts($user, $projectId, $task, $runs, $taskAuth);

            $fetched = $reports->fetchFile($file, $hosts);
            $disposition = $request->boolean('download') ? 'attachment' : 'inline';

            return response($fetched['body'], 200, [
                'Content-Type' => $fetched['contentType'],
                'Content-Disposition' => $disposition.'; filename="'.$fetched['safeName'].'"',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500);
        } catch (RuntimeException $e) {
            $code = in_array($e->getCode(), [404, 413, 422, 502, 503], true) ? $e->getCode() : 502;

            return response()->json(['ok' => false, 'error' => $e->getMessage()], $code);
        } catch (Throwable $e) {
            try {
                Log::warning('Semaphore plugin: report file fetch failed', ['task' => $task, 'exception' => get_class($e)]);
            } catch (Throwable) {
            }

            return response()->json(['ok' => false, 'error' => 'Unable to load report file.'], 502);
        }
    }
}
