<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;

/**
 * High-level orchestration for Semaphore UI templates, task execution, history, and live logs.
 */
final class TaskService
{
    public function __construct(private readonly SemaphoreClient $client) {}

    public function projectId(): int
    {
        $id = (int) config('semaphore.project_id', 0);
        if ($id <= 0) {
            throw new RuntimeException('SEMAPHORE_PROJECT_ID is not configured.');
        }

        return $id;
    }

    /**
     * Fetch allowlisted task templates for the configured project.
     * @return list<array{id:int,name:string,description:string,playbook:string,type:string,requiresConfirm:bool}>
     */
    public function templates(): array
    {
        $projectId = $this->projectId();
        $ttl = max(0, min(600, (int) config('semaphore.template_cache_seconds', 60)));
        $cacheKey = 'librenms-semaphore-templates:'.$projectId.':'.hash('sha256', (string) config('semaphore.url', ''));

        $fetch = fn (): array => $this->client->get("project/{$projectId}/templates");
        $raw = ($ttl > 0 && class_exists(Cache::class))
            ? Cache::remember($cacheKey, $ttl, $fetch)
            : $fetch();

        $result = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = (int) ($item['id'] ?? 0);
            $name = trim((string) ($item['name'] ?? ''));
            if ($id <= 0 || $name === '' || ! SemaphorePolicy::isTemplateAllowed($id)) {
                continue;
            }
            $result[] = [
                'id' => $id,
                'name' => $name,
                'description' => trim((string) ($item['description'] ?? '')),
                'playbook' => trim((string) ($item['playbook'] ?? '')),
                'type' => trim((string) ($item['type'] ?? '')),
                'requiresConfirm' => SemaphorePolicy::requiresTypedConfirmation($name),
            ];
        }

        usort($result, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $result;
    }

    /**
     * Fetch recent tasks for the configured project, enriched with template names.
     * @param list<array{id:int,name:string}> $templates
     * @return list<array<string,mixed>>
     */
    public function recentTasks(array $templates = [], int $limit = 40): array
    {
        $projectId = $this->projectId();
        $raw = $this->client->get("project/{$projectId}/tasks/last");
        $templateMap = [];
        foreach ($templates as $tpl) {
            $templateMap[(int) $tpl['id']] = (string) $tpl['name'];
        }

        $tasks = [];
        foreach (array_slice($raw, 0, max(1, min(100, $limit))) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $tasks[] = $this->normalizeTask($item, $templateMap);
        }

        return $tasks;
    }

    /**
     * Filter project tasks down to those targeting a specific LibreNMS device.
     * @param list<array<string,mixed>> $tasks
     * @return list<array<string,mixed>>
     */
    public static function tasksForDevice(object $device, array $tasks): array
    {
        $needles = [];
        $hostname = strtolower(trim((string) ($device->hostname ?? '')));
        if ($hostname !== '') {
            $needles[$hostname] = true;
        }
        $ip = SemaphorePolicy::deviceIp($device);
        if ($ip !== null) {
            $needles[strtolower($ip)] = true;
        }
        if ($needles === []) {
            return [];
        }

        $matched = [];
        foreach ($tasks as $task) {
            $limitStr = (string) ($task['limit'] ?? '');
            if ($limitStr !== '') {
                foreach (explode(',', $limitStr) as $tok) {
                    $tok = strtolower(trim($tok));
                    if ($tok !== '' && isset($needles[$tok])) {
                        $matched[] = $task;
                        continue 2;
                    }
                }
            }
            $msg = strtolower((string) ($task['message'] ?? ''));
            if ($msg !== '') {
                foreach (array_keys($needles) as $needle) {
                    if (str_contains($msg, $needle)) {
                        $matched[] = $task;
                        continue 2;
                    }
                }
            }
        }

        return $matched;
    }

    /**
     * Trigger a Semaphore task scoped strictly to validated Ansible host limits.
     * @param list<string> $targets
     * @return array<string,mixed>
     */
    public function trigger(
        int $templateId,
        array $targets,
        string $username,
        bool $dryRun = false,
        bool $debug = false,
        ?string $note = null,
        ?string $scopeLabel = null,
    ): array {
        if (! SemaphorePolicy::isTemplateAllowed($templateId)) {
            throw new InvalidArgumentException('Selected template is not allowed.');
        }

        $templates = $this->templates();
        $templateMap = [];
        $found = null;
        foreach ($templates as $tpl) {
            $templateMap[$tpl['id']] = $tpl['name'];
            if ($tpl['id'] === $templateId) {
                $found = $tpl;
            }
        }
        if ($found === null) {
            throw new InvalidArgumentException('Selected template does not exist in this Semaphore project.');
        }

        $limit = SemaphorePolicy::buildLimit($targets);
        $message = SemaphorePolicy::sanitizeMessage($username, $note, $scopeLabel);

        $projectId = $this->projectId();
        $created = $this->client->post("project/{$projectId}/tasks", [
            'template_id' => $templateId,
            'limit' => $limit,
            'dry_run' => $dryRun,
            'debug' => $debug,
            'message' => $message,
        ]);

        return $this->normalizeTask($created, $templateMap);
    }

    /**
     * Fetch task metadata and sanitized console output lines.
     * @return array{task:array<string,mixed>,lines:list<array{time:string,output:string}>,terminal:bool}
     */
    public function taskWithOutput(int $taskId): array
    {
        if ($taskId <= 0) {
            throw new InvalidArgumentException('Invalid task ID.');
        }
        $projectId = $this->projectId();
        $rawTask = $this->client->get("project/{$projectId}/tasks/{$taskId}");
        $rawOutput = $this->client->get("project/{$projectId}/tasks/{$taskId}/output");

        $lines = [];
        foreach ($rawOutput as $row) {
            if (! is_array($row)) {
                continue;
            }
            $lines[] = [
                'time' => (string) ($row['time'] ?? ''),
                'output' => SemaphorePolicy::stripAnsi((string) ($row['output'] ?? '')),
            ];
        }

        $task = $this->normalizeTask($rawTask, []);

        return [
            'task' => $task,
            'lines' => $lines,
            'terminal' => SemaphorePolicy::isTerminalStatus((string) $task['status']),
        ];
    }

    public function stopTask(int $taskId): void
    {
        if ($taskId <= 0) {
            throw new InvalidArgumentException('Invalid task ID.');
        }
        $projectId = $this->projectId();
        $this->client->post("project/{$projectId}/tasks/{$taskId}/stop");
    }

    /**
     * @param array<string,mixed> $raw
     * @param array<int,string> $templateMap
     * @return array<string,mixed>
     */
    public function normalizeTask(array $raw, array $templateMap): array
    {
        $id = (int) ($raw['id'] ?? 0);
        $templateId = (int) ($raw['template_id'] ?? 0);
        $status = strtolower(trim((string) ($raw['status'] ?? 'unknown')));
        $start = is_string($raw['start'] ?? null) ? $raw['start'] : null;
        $end = is_string($raw['end'] ?? null) ? $raw['end'] : null;
        $duration = null;
        if ($start !== null && $end !== null) {
            $s = strtotime($start);
            $e = strtotime($end);
            if ($s !== false && $e !== false && $e >= $s) {
                $duration = $e - $s;
            }
        }

        $directUrl = null;
        if (config('semaphore.show_direct_link', true) && $id > 0) {
            $base = rtrim((string) config('semaphore.url', ''), '/');
            $proj = (int) config('semaphore.project_id', 0);
            if ($base !== '' && $proj > 0) {
                $directUrl = "{$base}/project/{$proj}/history?t={$id}";
            }
        }

        return [
            'id' => $id,
            'template_id' => $templateId,
            'template_name' => $templateMap[$templateId] ?? (trim((string) ($raw['tpl_alias'] ?? '')) ?: "Template #{$templateId}"),
            'status' => $status,
            'limit' => trim((string) ($raw['limit'] ?? '')),
            'dry_run' => ! empty($raw['dry_run']),
            'debug' => ! empty($raw['debug']),
            'message' => trim((string) ($raw['message'] ?? '')),
            'created' => (string) ($raw['created'] ?? ''),
            'start' => $start ?? '',
            'end' => $end ?? '',
            'durationSeconds' => $duration,
            'url' => $directUrl,
        ];
    }
}
