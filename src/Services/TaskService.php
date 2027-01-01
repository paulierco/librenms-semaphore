<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\Exceptions\LimitMismatchException;
use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreHttpException;
use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreTransportException;
use RuntimeException;

/**
 * High-level orchestration for Semaphore UI projects, templates, surveys,
 * task execution, schedules, history, and live console logs.
 */
final class TaskService
{
    /** @var array<string,string> Sanitized degraded-service warnings keyed by API section */
    private array $warnings = [];

    public function __construct(private readonly SemaphoreClient $client) {}

    /** @return array<string,string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function clearWarnings(): void
    {
        $this->warnings = [];
    }

    /** Invalidate cached project & template metadata after resource modifications (Section 9 #8). */
    public static function invalidateProjectCaches(?int $projectId = null): void
    {
        if (! class_exists(Cache::class)) {
            return;
        }
        $urlHash = hash('sha256', (string) config('semaphore.url', ''));
        try {
            Cache::forget('librenms-semaphore-projects:'.$urlHash);
            if ($projectId !== null && $projectId > 0) {
                Cache::forget('librenms-semaphore-v020-templates:'.$projectId.':'.$urlHash);
            }
        } catch (\Throwable) {
        }
    }

    private function recordDegraded(string $section, \Throwable $e): void
    {
        if ($e instanceof SemaphoreHttpException) {
            $reason = match ($e->statusCode) {
                401 => 'HTTP 401 — API token expired or invalid',
                403 => 'HTTP 403 — API token lacks permission',
                404 => 'HTTP 404 — endpoint not supported by this Semaphore version',
                default => $e->statusCode >= 500
                    ? "HTTP {$e->statusCode} — Semaphore server error"
                    : "HTTP {$e->statusCode} — Semaphore rejected request",
            };
        } elseif ($e instanceof SemaphoreTransportException) {
            $reason = 'Semaphore API unreachable or timed out';
        } else {
            $reason = 'Semaphore API request failed';
        }
        $this->warnings[$section] = $reason;
    }

    /**
     * Resolve and validate the active Semaphore project ID.
     */
    public function resolveProjectId(?int $requested = null): int
    {
        if ($requested !== null && $requested > 0) {
            if (! SemaphorePolicy::isProjectAllowed($requested)) {
                throw new InvalidArgumentException("Semaphore project #{$requested} is not enabled.");
            }

            return $requested;
        }
        $configured = SemaphorePolicy::configuredProjectIds();
        if ($configured !== []) {
            return $configured[0];
        }
        if (SemaphorePolicy::isAutoProjects()) {
            $projects = $this->projects();
            if ($projects !== []) {
                return $projects[0]['id'];
            }
        }
        throw new RuntimeException('SEMAPHORE_PROJECT_ID is not configured.');
    }

    /** Backward-compatible default project ID getter. */
    public function projectId(): int
    {
        return $this->resolveProjectId();
    }

    /**
     * List accessible configured Semaphore projects ({id, name}).
     * @return list<array{id:int,name:string}>
     */
    public function projects(): array
    {
        $configured = SemaphorePolicy::configuredProjectIds();
        $isAuto = SemaphorePolicy::isAutoProjects();
        $ttl = max(0, min(600, (int) config('semaphore.template_cache_seconds', 60)));
        $cacheKey = 'librenms-semaphore-projects:'.hash('sha256', (string) config('semaphore.url', ''));

        $raw = [];
        try {
            $fetch = fn (): array => $this->client->get('projects');
            $raw = ($ttl > 0 && class_exists(Cache::class))
                ? Cache::remember($cacheKey, $ttl, $fetch)
                : $fetch();
        } catch (\Throwable $e) {
            // Fall back to configured project IDs if /api/projects is restricted, while surfacing degraded status.
            $this->recordDegraded('projects', $e);
            $raw = [];
        }

        $namesById = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = (int) ($item['id'] ?? 0);
            $name = trim((string) ($item['name'] ?? ''));
            if ($id > 0) {
                $namesById[$id] = $name !== '' ? $name : "Project #{$id}";
            }
        }

        $projects = [];
        if ($isAuto) {
            foreach ($namesById as $id => $name) {
                $projects[] = ['id' => $id, 'name' => $name];
            }
        } else {
            foreach ($configured as $id) {
                $projects[] = ['id' => $id, 'name' => $namesById[$id] ?? "Project #{$id}"];
            }
        }

        return $projects;
    }

    /**
     * Fetch allowlisted task templates (including survey_vars & override flags) for a project.
     * @return list<array<string,mixed>>
     */
    public function templates(?int $projectId = null): array
    {
        $proj = $this->resolveProjectId($projectId);
        $ttl = max(0, min(600, (int) config('semaphore.template_cache_seconds', 60)));
        $cacheKey = 'librenms-semaphore-v020-templates:'.$proj.':'.hash('sha256', (string) config('semaphore.url', ''));

        $fetch = fn (): array => $this->client->get("project/{$proj}/templates");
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
            $surveyVars = [];
            foreach ((is_array($item['survey_vars'] ?? null) ? $item['survey_vars'] : []) as $sv) {
                if (! is_array($sv)) {
                    continue;
                }
                $svName = trim((string) ($sv['name'] ?? ''));
                if ($svName === '') {
                    continue;
                }
                $enumValues = [];
                foreach ((is_array($sv['values'] ?? null) ? $sv['values'] : []) as $opt) {
                    if (! is_array($opt)) {
                        continue;
                    }
                    $optVal = (string) ($opt['value'] ?? '');
                    $optName = trim((string) ($opt['name'] ?? $optVal));
                    if ($optVal !== '') {
                        $enumValues[] = ['name' => $optName !== '' ? $optName : $optVal, 'value' => $optVal];
                    }
                }
                $surveyVars[] = [
                    'name' => $svName,
                    'title' => trim((string) ($sv['title'] ?? $svName)),
                    'description' => trim((string) ($sv['description'] ?? '')),
                    'type' => strtolower(trim((string) ($sv['type'] ?? 'string'))) ?: 'string',
                    'required' => ! empty($sv['required']),
                    'values' => $enumValues,
                ];
            }

            $lastStatus = null;
            if (is_array($item['last_task'] ?? null) && ! empty($item['last_task']['status'])) {
                $lastStatus = strtolower(trim((string) $item['last_task']['status']));
            }

            $result[] = [
                'id' => $id,
                'name' => $name,
                'description' => trim((string) ($item['description'] ?? '')),
                'playbook' => trim((string) ($item['playbook'] ?? '')),
                'type' => trim((string) ($item['type'] ?? '')),
                'view_id' => (int) ($item['view_id'] ?? 0),
                'repository_id' => (int) ($item['repository_id'] ?? 0),
                'inventory_id' => (int) ($item['inventory_id'] ?? 0),
                'environment_id' => (int) ($item['environment_id'] ?? 0),
                'requiresConfirm' => SemaphorePolicy::requiresTypedConfirmation($name),
                'safeDryRun' => SemaphorePolicy::isDryRunBypassAllowed($id),
                'allowBranch' => ! empty($item['allow_override_branch_in_task']),
                'allowLimit' => isset($item['task_params']) && is_array($item['task_params']) && ! empty($item['task_params']['allow_override_limit']),
                'surveyVars' => $surveyVars,
                'lastStatus' => $lastStatus,
            ];
        }

        usort($result, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $result;
    }

    /**
     * Fetch recent tasks for a project, enriched with template names.
     * @param list<array<string,mixed>> $templates
     * @return list<array<string,mixed>>
     */
    public function recentTasks(array $templates = [], int $limit = 40, ?int $projectId = null): array
    {
        $proj = $this->resolveProjectId($projectId);
        $raw = $this->client->get("project/{$proj}/tasks/last");
        $templateMap = [];
        $templateById = [];
        foreach ($templates as $tpl) {
            $templateMap[(int) $tpl['id']] = (string) $tpl['name'];
            $templateById[(int) $tpl['id']] = $tpl;
        }

        $tasks = [];
        foreach (array_slice($raw, 0, max(1, min(100, $limit))) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $tid = (int) ($item['template_id'] ?? 0);
            $tasks[] = $this->normalizeTask($item, $templateMap, $proj, $templateById[$tid]['surveyVars'] ?? []);
        }

        return $tasks;
    }

    /**
     * Filter project tasks down to those targeting a specific LibreNMS device.
     *
     * Uses exact `device_id` membership from persistent `semaphore_runs` records whenever
     * available, falling back ONLY to exact token equality on `--limit` for external tasks
     * started outside LibreNMS (never substring matching on task messages).
     *
     * @param list<array<string,mixed>> $tasks
     * @param array<int,array{device_ids:list<int>}> $runRecordsByTaskId
     * @return list<array<string,mixed>>
     */
    public static function tasksForDevice(object $device, array $tasks, array $runRecordsByTaskId = []): array
    {
        $deviceId = (int) ($device->device_id ?? 0);
        $needles = [];
        $hostname = strtolower(trim((string) ($device->hostname ?? '')));
        if ($hostname !== '') {
            $needles[$hostname] = true;
        }
        $ip = SemaphorePolicy::deviceIp($device);
        if ($ip !== null) {
            $needles[strtolower($ip)] = true;
        }

        $matched = [];
        foreach ($tasks as $task) {
            $tid = (int) ($task['id'] ?? 0);
            if ($tid > 0 && isset($runRecordsByTaskId[$tid])) {
                if ($deviceId > 0 && in_array($deviceId, $runRecordsByTaskId[$tid]['device_ids'], true)) {
                    $matched[] = $task;
                }
                continue;
            }

            if ($needles === []) {
                continue;
            }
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
        }

        return $matched;
    }

    /**
     * Trigger a Semaphore task with validated limit, survey_vars, diff, tags, and git_branch.
     * @param list<string> $targets
     * @param array<string,mixed> $surveyInput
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
        ?int $projectId = null,
        bool $diff = false,
        ?string $tags = null,
        ?string $skipTags = null,
        ?string $gitBranch = null,
        array $surveyInput = [],
    ): array {
        if (! SemaphorePolicy::isTemplateAllowed($templateId)) {
            throw new InvalidArgumentException('Selected template is not allowed.');
        }

        $proj = $this->resolveProjectId($projectId);
        $templates = $this->templates($proj);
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

        // Fail closed: require explicit task_params.allow_override_limit = true.
        if (empty($found['allowLimit'])) {
            throw new InvalidArgumentException("Template '{$found['name']}' does not allow overriding --limit (allow_override_limit is disabled or missing in Semaphore). Refusing execution to protect per-device authorization.");
        }

        $limit = SemaphorePolicy::buildLimit($targets);
        $message = SemaphorePolicy::sanitizeMessage($username, $note, $scopeLabel);
        $cleanTags = SemaphorePolicy::validateTags($tags);
        $cleanSkipTags = SemaphorePolicy::validateTags($skipTags);
        $cleanBranch = SemaphorePolicy::validateGitBranch($gitBranch);
        if ($cleanBranch !== '') {
            if (empty($found['allowBranch'])) {
                throw new InvalidArgumentException("Template '{$found['name']}' does not allow overriding the Git branch.");
            }
            if (! SemaphorePolicy::isGitRefAllowed($cleanBranch)) {
                throw new InvalidArgumentException("Git ref '{$cleanBranch}' is not permitted by SEMAPHORE_ALLOWED_GIT_REFS.");
            }
        }
        $validatedSurvey = SemaphorePolicy::validateSurveyVars($found['surveyVars'] ?? [], $surveyInput);

        $payload = [
            'template_id' => $templateId,
            'limit' => $limit,
            'dry_run' => $dryRun,
            'diff' => $diff,
            'debug' => $debug,
            'message' => $message,
        ];
        if ($cleanTags !== '') {
            $payload['tags'] = $cleanTags;
        }
        if ($cleanSkipTags !== '') {
            $payload['skip_tags'] = $cleanSkipTags;
        }
        if ($cleanBranch !== '') {
            $payload['git_branch'] = $cleanBranch;
        }
        if ($validatedSurvey !== []) {
            $encoded = json_encode($validatedSurvey, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded)) {
                $payload['environment'] = $encoded;
            }
        }

        $created = $this->client->post("project/{$proj}/tasks", $payload);
        $normalized = $this->normalizeTask($created, $templateMap, $proj);

        // Post-submission fail-closed check: re-fetch if create response omitted `limit`.
        $tid = (int) ($normalized['id'] ?? 0);
        $returnedLimit = trim((string) ($normalized['limit'] ?? ''));
        if ($returnedLimit === '' && $tid > 0) {
            try {
                $fetched = $this->client->get("project/{$proj}/tasks/{$tid}");
                $returnedLimit = self::extractTaskLimit($fetched);
            } catch (\Throwable) {
            }
        }
        if ($returnedLimit !== $limit) {
            $stopOk = false;
            if ($tid > 0) {
                try {
                    $this->client->post("project/{$proj}/tasks/{$tid}/stop", ['force' => false]);
                    $stopOk = true;
                } catch (\Throwable) {
                }
            }
            throw new LimitMismatchException($tid, $limit, $returnedLimit, $stopOk);
        }

        return $normalized;
    }

    /**
     * Fetch task metadata only (used for per-task authorization before stop/delete).
     * @return array<string,mixed>
     */
    public function taskMetadata(int $taskId, ?int $projectId = null): array
    {
        if ($taskId <= 0) {
            throw new InvalidArgumentException('Invalid task ID.');
        }
        $proj = $this->resolveProjectId($projectId);
        $rawTask = $this->client->get("project/{$proj}/tasks/{$taskId}");

        return $this->normalizeTask($rawTask, [], $proj);
    }

    /**
     * Fetch task metadata and console output lines (both ANSI-preserved raw and plain output).
     *
     * Supports cursor-based incremental retrieval (`$afterLine`), server-side buffering via
     * Laravel Cache for terminal/burst polls, and tail-window line caps (`max_log_lines`).
     *
     * @return array{
     *   task:array<string,mixed>,
     *   lines:list<array{time:string,output:string,raw:string}>,
     *   terminal:bool,
     *   cursor:int,
     *   nextCursor:int,
     *   totalLines:int,
     *   truncated:bool,
     *   incremental:bool
     * }
     */
    public function taskWithOutput(int $taskId, ?int $projectId = null, int $afterLine = 0, ?int $maxLines = null): array
    {
        if ($taskId <= 0) {
            throw new InvalidArgumentException('Invalid task ID.');
        }
        $proj = $this->resolveProjectId($projectId);
        $after = max(0, $afterLine);
        $cap = max(100, min(50000, $maxLines ?? (int) config('semaphore.max_log_lines', 5000)));
        $cacheKey = 'librenms-semaphore-task-out:'.$proj.':'.$taskId.':'.hash('sha256', (string) config('semaphore.url', ''));

        $cached = class_exists(Cache::class) ? Cache::get($cacheKey) : null;
        if (is_array($cached) && isset($cached['task'], $cached['rawOutput']) && is_array($cached['task']) && is_array($cached['rawOutput'])) {
            $task = $cached['task'];
            $rawOutput = $cached['rawOutput'];
            $terminal = ! empty($cached['terminal']);
        } else {
            $rawTask = $this->client->get("project/{$proj}/tasks/{$taskId}");
            $rawOutput = $this->client->get("project/{$proj}/tasks/{$taskId}/output");
            $task = $this->normalizeTask($rawTask, [], $proj);
            $terminal = SemaphorePolicy::isTerminalStatus((string) $task['status']);

            if (class_exists(Cache::class)) {
                // Keep the cache very short even for terminal tasks: Semaphore can expose a
                // terminal status just before the last output batch is visible, and caching
                // that partial snapshot would hide the final report for the whole TTL.
                // Cap cached output lines to prevent Redis/DB cache bloat on very large Ansible runs (#21).
                $maxCachedLines = max($cap * 2, 10000);
                $cacheLines = count($rawOutput) > $maxCachedLines ? array_slice($rawOutput, -$maxCachedLines) : $rawOutput;
                Cache::put($cacheKey, [
                    'task' => $task,
                    'rawOutput' => $cacheLines,
                    'terminal' => $terminal,
                ], 2);
            }
        }

        $total = count($rawOutput);
        $truncated = false;
        $incremental = false;

        if ($after > 0 && $after <= $total) {
            $slice = array_slice($rawOutput, $after);
            $incremental = true;
            if (count($slice) > $cap) {
                $slice = array_slice($slice, -$cap);
                $truncated = true;
            }
        } else {
            if ($total > $cap) {
                $slice = array_slice($rawOutput, -$cap);
                $truncated = true;
            } else {
                $slice = $rawOutput;
            }
        }

        $redact = (bool) config('semaphore.redact_logs', true);
        $lines = [];
        $inPrivateKey = false;
        foreach ($slice as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rawLine = (string) ($row['output'] ?? '');
            if ($redact) {
                $res = SemaphorePolicy::redactSensitiveLine($rawLine, $inPrivateKey);
                $rawLine = $res['line'];
                $inPrivateKey = $res['inPrivateKey'];
            }
            $lines[] = [
                'time' => (string) ($row['time'] ?? ''),
                'raw' => $rawLine,
                'output' => SemaphorePolicy::stripAnsi($rawLine),
            ];
        }
        $plainOutput = implode("\n", array_map(static fn (array $l): string => $l['output'], $lines));

        return [
            'task' => $task,
            'lines' => $lines,
            'output' => $plainOutput,
            'terminal' => $terminal,
            'cursor' => $after,
            'nextCursor' => $total,
            'totalLines' => $total,
            'truncated' => $truncated,
            'incremental' => $incremental,
        ];
    }

    public function stopTask(int $taskId, ?int $projectId = null): void
    {
        if ($taskId <= 0) {
            throw new InvalidArgumentException('Invalid task ID.');
        }
        $proj = $this->resolveProjectId($projectId);
        $this->client->post("project/{$proj}/tasks/{$taskId}/stop", ['force' => false]);
    }

    public function deleteTask(int $taskId, ?int $projectId = null): void
    {
        if ($taskId <= 0) {
            throw new InvalidArgumentException('Invalid task ID.');
        }
        $proj = $this->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/tasks/{$taskId}");
    }

    public function stopTemplateTasks(int $templateId, ?int $projectId = null): void
    {
        if ($templateId <= 0 || ! SemaphorePolicy::isTemplateAllowed($templateId)) {
            throw new InvalidArgumentException('Selected template is not allowed.');
        }
        $proj = $this->resolveProjectId($projectId);
        $this->client->post("project/{$proj}/templates/{$templateId}/stop_all_tasks", ['force' => false]);
    }

    /**
     * Fetch Semaphore cron schedules for a project.
     * @param list<array<string,mixed>> $templates
     * @return list<array<string,mixed>>
     */
    public function schedules(array $templates = [], ?int $projectId = null): array
    {
        $proj = $this->resolveProjectId($projectId);
        $templateMap = [];
        foreach ($templates as $tpl) {
            $templateMap[(int) $tpl['id']] = (string) $tpl['name'];
        }

        try {
            $raw = $this->client->get("project/{$proj}/schedules");
        } catch (\Throwable $e) {
            $this->recordDegraded('schedules', $e);

            return [];
        }

        $schedules = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = (int) ($item['id'] ?? 0);
            $tplId = (int) ($item['template_id'] ?? 0);
            if ($id <= 0 || ! SemaphorePolicy::isTemplateAllowed($tplId)) {
                continue;
            }
            $cronExpr = trim((string) ($item['cron_format'] ?? ''));
            $cronDesc = SemaphorePolicy::describeCron($cronExpr);
            $schedules[] = [
                'id' => $id,
                'project_id' => $proj,
                'template_id' => $tplId,
                'template_name' => $templateMap[$tplId] ?? "Template #{$tplId}",
                'name' => trim((string) ($item['name'] ?? '')),
                'cron' => $cronExpr,
                'cron_summary' => $cronDesc['summary'],
                'next_run' => $cronDesc['nextRun'],
                'next_in' => $cronDesc['nextIn'],
                'active' => ! empty($item['active']),
            ];
        }

        return $schedules;
    }

    /** Pause or resume a Semaphore schedule. */
    public function setScheduleActive(int $scheduleId, bool $active, ?int $projectId = null): void
    {
        if ($scheduleId <= 0) {
            throw new InvalidArgumentException('Invalid schedule ID.');
        }
        $proj = $this->resolveProjectId($projectId);
        try {
            $this->client->put("project/{$proj}/schedules/{$scheduleId}/active", ['active' => $active]);
        } catch (\Throwable) {
            // Fallback for older Semaphore builds that update via PUT /schedules/{id}.
            $current = $this->client->get("project/{$proj}/schedules/{$scheduleId}");
            $current['active'] = $active;
            $this->client->put("project/{$proj}/schedules/{$scheduleId}", $current);
        }
    }

    /**
     * Create a new Semaphore cron schedule attached to an allowlisted template.
     * @return array<string,mixed>
     */
    public function createSchedule(int $templateId, string $name, string $cron, bool $active = true, ?int $projectId = null): array
    {
        if (! SemaphorePolicy::isTemplateAllowed($templateId)) {
            throw new InvalidArgumentException('Selected template is not allowed.');
        }
        $proj = $this->resolveProjectId($projectId);
        $cleanName = SemaphorePolicy::validateScheduleName($name);
        $cleanCron = SemaphorePolicy::validateCron($cron);

        $templates = $this->templates($proj);
        $templateName = null;
        foreach ($templates as $tpl) {
            if ($tpl['id'] === $templateId) {
                $templateName = $tpl['name'];
                break;
            }
        }
        if ($templateName === null) {
            throw new InvalidArgumentException('Selected template does not exist in this Semaphore project.');
        }

        if (SemaphorePolicy::requiresTypedConfirmation($templateName)) {
            if ((bool) config('semaphore.require_maintenance', false)) {
                throw new InvalidArgumentException('Disruptive templates cannot be scheduled via Semaphore cron while SEMAPHORE_REQUIRE_MAINTENANCE is enabled.');
            }
            if (! (bool) config('semaphore.allow_disruptive_schedules', false)) {
                throw new InvalidArgumentException('Scheduling disruptive/upgrade templates is blocked by default. Enable SEMAPHORE_ALLOW_DISRUPTIVE_SCHEDULES in Semaphore Settings to allow unattended schedules.');
            }
        }

        $created = $this->client->post("project/{$proj}/schedules", [
            'project_id' => $proj,
            'template_id' => $templateId,
            'name' => $cleanName,
            'cron_format' => $cleanCron,
            'active' => $active,
        ]);

        $createdCron = trim((string) ($created['cron_format'] ?? $cleanCron));
        $cronDesc = SemaphorePolicy::describeCron($createdCron);

        return [
            'id' => (int) ($created['id'] ?? 0),
            'project_id' => $proj,
            'template_id' => $templateId,
            'template_name' => $templateName,
            'name' => trim((string) ($created['name'] ?? $cleanName)),
            'cron' => $createdCron,
            'cron_summary' => $cronDesc['summary'],
            'next_run' => $cronDesc['nextRun'],
            'next_in' => $cronDesc['nextIn'],
            'active' => ! empty($created['active']),
        ];
    }

    /** Delete a Semaphore schedule. */
    public function deleteSchedule(int $scheduleId, ?int $projectId = null): void
    {
        if ($scheduleId <= 0) {
            throw new InvalidArgumentException('Invalid schedule ID.');
        }
        $proj = $this->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/schedules/{$scheduleId}");
    }

    /**
     * Read-only project metadata: repositories, inventories, and variable group names
     * (never emits secret values or environment JSON payloads).
     * @return array{repositories:list<array<string,mixed>>,inventories:list<array<string,mixed>>,environments:list<array<string,mixed>>}
     */
    public function projectInfo(?int $projectId = null, bool $includeSensitive = false): array
    {
        $proj = $this->resolveProjectId($projectId);
        $safeGet = function (string $path, ?string $section = null): array {
            try {
                return $this->client->get($path);
            } catch (\Throwable $e) {
                if ($section !== null) {
                    $this->recordDegraded($section, $e);
                }

                return [];
            }
        };

        $repos = [];
        foreach ($safeGet("project/{$proj}/repositories", 'repositories') as $r) {
            if (! is_array($r)) { continue; }
            $repos[] = [
                'id' => (int) ($r['id'] ?? 0),
                'name' => trim((string) ($r['name'] ?? '')),
                'git_url' => trim((string) ($r['git_url'] ?? '')),
                'git_branch' => trim((string) ($r['git_branch'] ?? '')),
            ];
        }

        $inventories = [];
        foreach ($safeGet("project/{$proj}/inventory", 'inventories') as $inv) {
            if (! is_array($inv)) { continue; }
            $inventories[] = [
                'id' => (int) ($inv['id'] ?? 0),
                'name' => trim((string) ($inv['name'] ?? '')),
                'type' => trim((string) ($inv['type'] ?? '')),
            ];
        }

        $envs = [];
        foreach ($safeGet("project/{$proj}/environment", 'environments') as $env) {
            if (! is_array($env)) { continue; }
            $envs[] = [
                'id' => (int) ($env['id'] ?? 0),
                'name' => trim((string) ($env['name'] ?? '')),
            ];
        }

        $keys = [];
        foreach ($safeGet("project/{$proj}/keys") as $key) {
            if (! is_array($key)) { continue; }
            $keys[] = [
                'id' => (int) ($key['id'] ?? 0),
                'name' => trim((string) ($key['name'] ?? '')),
                'type' => trim((string) ($key['type'] ?? '')),
            ];
        }

        $integrations = [];
        foreach ($safeGet("project/{$proj}/integrations") as $intg) {
            if (! is_array($intg)) { continue; }
            $integrations[] = [
                'id' => (int) ($intg['id'] ?? 0),
                'name' => trim((string) ($intg['name'] ?? '')),
                'template_id' => (int) ($intg['template_id'] ?? 0),
            ];
        }

        $runners = [];
        foreach ($safeGet("project/{$proj}/runners") as $runner) {
            if (! is_array($runner)) { continue; }
            $runners[] = [
                'id' => (int) ($runner['id'] ?? 0),
                'name' => trim((string) ($runner['name'] ?? '')),
                'active' => ! empty($runner['active']),
                'state' => trim((string) ($runner['state'] ?? '')),
                'tag' => trim((string) ($runner['tag'] ?? '')),
            ];
        }

        $rawInfo = $safeGet('info');
        $system = [
            'version' => trim((string) ($rawInfo['version'] ?? '')),
            'ansible' => trim((string) ($rawInfo['ansible'] ?? '')),
        ];

        $rawProj = $safeGet("project/{$proj}");
        $project = [
            'id' => (int) ($rawProj['id'] ?? $proj),
            'name' => trim((string) ($rawProj['name'] ?? '')),
            'alert' => ! empty($rawProj['alert']),
            'alert_chat' => trim((string) ($rawProj['alert_chat'] ?? '')),
            'max_parallel_tasks' => (int) ($rawProj['max_parallel_tasks'] ?? 0),
        ];

        $users = [];
        foreach ($safeGet("project/{$proj}/users") as $u) {
            if (! is_array($u)) { continue; }
            $users[] = [
                'id' => (int) ($u['id'] ?? 0),
                'name' => trim((string) ($u['name'] ?? '')),
                'username' => trim((string) ($u['username'] ?? '')),
                'role' => trim((string) ($u['role'] ?? '')),
            ];
        }

        $rawRole = $safeGet("project/{$proj}/role");
        $currentRole = trim((string) ($rawRole['role'] ?? ''));

        // Secret storages, global Semaphore users, and API tokens are ONLY fetched for plugin admins
        // with SEMAPHORE_MANAGE_USERS=true (#2).
        $secretStorages = [];
        $allUsers = [];
        $apiTokens = [];
        if ($includeSensitive) {
            foreach ($safeGet("project/{$proj}/secret_storages") as $ss) {
                if (! is_array($ss)) { continue; }
                $secretStorages[] = [
                    'id' => (int) ($ss['id'] ?? 0),
                    'name' => trim((string) ($ss['name'] ?? '')),
                    'type' => trim((string) ($ss['type'] ?? '')),
                ];
            }

            foreach ($safeGet('users') as $su) {
                if (! is_array($su)) { continue; }
                $suId = (int) ($su['id'] ?? 0);
                if ($suId <= 0) { continue; }
                $allUsers[] = [
                    'id' => $suId,
                    'name' => trim((string) ($su['name'] ?? '')),
                    'username' => trim((string) ($su['username'] ?? '')),
                    'email' => trim((string) ($su['email'] ?? '')),
                    'admin' => ! empty($su['admin']),
                ];
            }

            foreach ($safeGet('user/tokens') as $tok) {
                if (! is_array($tok)) { continue; }
                $tid = trim((string) ($tok['id'] ?? ''));
                if ($tid === '') { continue; }
                $apiTokens[] = [
                    'id' => $tid,
                    'created' => trim((string) ($tok['created'] ?? '')),
                    'expired' => ! empty($tok['expired']),
                ];
            }
        }

        return [
            'repositories' => $repos,
            'inventories' => $inventories,
            'environments' => $envs,
            'keys' => $keys,
            'integrations' => $integrations,
            'runners' => $runners,
            'system' => $system,
            'project' => $project,
            'users' => $users,
            'currentRole' => $currentRole,
            'secretStorages' => $secretStorages,
            'allUsers' => $allUsers,
            'apiTokens' => $apiTokens,
        ];
    }

    /**
     * Fetch Semaphore Views (template category tabs) for a project.
     * @return list<array{id:int,title:string,position:int}>
     */
    public function views(?int $projectId = null): array
    {
        $proj = $this->resolveProjectId($projectId);
        try {
            $raw = $this->client->get("project/{$proj}/views");
        } catch (\Throwable $e) {
            $this->recordDegraded('views', $e);

            return [];
        }
        $views = [];
        foreach ($raw as $v) {
            if (! is_array($v)) { continue; }
            $id = (int) ($v['id'] ?? 0);
            $title = trim((string) ($v['title'] ?? ''));
            if ($id > 0 && $title !== '') {
                $views[] = ['id' => $id, 'title' => $title, 'position' => (int) ($v['position'] ?? 0)];
            }
        }
        usort($views, static fn (array $a, array $b): int => ($a['position'] <=> $b['position']) ?: strcasecmp($a['title'], $b['title']));

        return $views;
    }

    /**
     * Fetch Semaphore project audit/activity events.
     * @return list<array{id:int,created:string,username:string,object_type:string,object_id:int,description:string}>
     */
    public function events(int $limit = 40, ?int $projectId = null): array
    {
        $proj = $this->resolveProjectId($projectId);
        try {
            $raw = $this->client->get("project/{$proj}/events");
        } catch (\Throwable $e) {
            $this->recordDegraded('events', $e);

            return [];
        }
        $events = [];
        foreach (array_slice($raw, 0, max(1, min(100, $limit))) as $ev) {
            if (! is_array($ev)) { continue; }
            $events[] = [
                'id' => (int) ($ev['id'] ?? 0),
                'created' => (string) ($ev['created'] ?? ''),
                'username' => trim((string) ($ev['username'] ?? '')),
                'object_type' => trim((string) ($ev['object_type'] ?? '')),
                'object_id' => (int) ($ev['object_id'] ?? 0),
                'description' => trim((string) ($ev['description'] ?? '')),
            ];
        }

        return $events;
    }

    /**
     * Fetch recent tasks for a single allowlisted template.
     * @return list<array<string,mixed>>
     */
    public function templateTasks(int $templateId, int $limit = 15, ?int $projectId = null): array
    {
        if (! SemaphorePolicy::isTemplateAllowed($templateId)) {
            throw new InvalidArgumentException('Selected template is not allowed.');
        }
        $proj = $this->resolveProjectId($projectId);
        $raw = $this->client->get("project/{$proj}/templates/{$templateId}/tasks");
        $tasks = [];
        foreach (array_slice($raw, 0, max(1, min(50, $limit))) as $item) {
            if (! is_array($item)) { continue; }
            $tasks[] = $this->normalizeTask($item, [], $proj);
        }

        return $tasks;
    }

    /**
     * Export a Semaphore project backup JSON snapshot (admin-only, never cached).
     * @return array<string,mixed>
     */
    public function projectBackup(?int $projectId = null): array
    {
        $proj = $this->resolveProjectId($projectId);

        return $this->client->get("project/{$proj}/backup");
    }

    /**
     * Compute dashboard KPI stats from recent tasks and schedules.
     * @param list<array<string,mixed>> $tasks
     * @param list<array<string,mixed>> $schedules
     * @return array{total:int,success:int,failed:int,running:int,successRate:?float,activeSchedules:int,totalSchedules:int}
     */
    public static function computeStats(array $tasks, array $schedules): array
    {
        $total = count($tasks);
        $success = 0;
        $failed = 0;
        $running = 0;
        foreach ($tasks as $t) {
            $st = strtolower((string) ($t['status'] ?? ''));
            if ($st === 'success') { $success++; }
            elseif (in_array($st, ['error', 'failed', 'stopped'], true)) { $failed++; }
            elseif (in_array($st, ['running', 'waiting'], true)) { $running++; }
        }
        $finished = $success + $failed;
        $rate = $finished > 0 ? round(100.0 * $success / $finished, 1) : null;
        $activeSched = 0;
        foreach ($schedules as $s) {
            if (! empty($s['active'])) { $activeSched++; }
        }

        return [
            'total' => $total,
            'success' => $success,
            'failed' => $failed,
            'running' => $running,
            'successRate' => $rate,
            'activeSchedules' => $activeSched,
            'totalSchedules' => count($schedules),
        ];
    }

    /**
     * @param array<string,mixed> $raw
     * @param array<int,string> $templateMap
     * @param list<array<string,mixed>> $surveySchema
     * @return array<string,mixed>
     */
    public function normalizeTask(array $raw, array $templateMap, ?int $projectId = null, array $surveySchema = []): array
    {
        $id = (int) ($raw['id'] ?? 0);
        $templateId = (int) ($raw['template_id'] ?? 0);
        $proj = $projectId ?? ((int) ($raw['project_id'] ?? 0) ?: (SemaphorePolicy::configuredProjectIds()[0] ?? 0));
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
        if (config('semaphore.show_direct_link', true) && $id > 0 && $proj > 0) {
            $base = rtrim((string) config('semaphore.url', ''), '/');
            if ($base !== '') {
                $directUrl = "{$base}/project/{$proj}/history?t={$id}";
            }
        }

        // Extract only non-secret survey variables that match the template schema for safe Re-run replay.
        $surveyReplay = [];
        $rawEnv = is_string($raw['environment'] ?? null) ? trim($raw['environment']) : '';
        if ($rawEnv !== '' && $surveySchema !== []) {
            $decodedEnv = json_decode($rawEnv, true);
            if (is_array($decodedEnv)) {
                $allowedKeys = [];
                foreach ($surveySchema as $sv) {
                    $svName = (string) ($sv['name'] ?? '');
                    $svType = strtolower((string) ($sv['type'] ?? 'string'));
                    if ($svName !== '' && $svType !== 'secret') {
                        $allowedKeys[$svName] = true;
                    }
                }
                foreach ($decodedEnv as $k => $v) {
                    if (isset($allowedKeys[(string) $k]) && is_scalar($v)) {
                        $surveyReplay[(string) $k] = (string) $v;
                    }
                }
            }
        }

        return [
            'id' => $id,
            'project_id' => $proj,
            'template_id' => $templateId,
            'template_name' => $templateMap[$templateId] ?? (trim((string) ($raw['tpl_alias'] ?? '')) ?: "Template #{$templateId}"),
            'status' => $status,
            'limit' => self::extractTaskLimit($raw),
            'dry_run' => ! empty($raw['dry_run']),
            'diff' => ! empty($raw['diff']),
            'debug' => ! empty($raw['debug']),
            'tags' => trim((string) ($raw['tags'] ?? '')),
            'skip_tags' => trim((string) ($raw['skip_tags'] ?? '')),
            'git_branch' => trim((string) ($raw['git_branch'] ?? '')),
            'survey' => $surveyReplay,
            'message' => trim((string) ($raw['message'] ?? '')),
            'created' => (string) ($raw['created'] ?? ''),
            'start' => $start ?? '',
            'end' => $end ?? '',
            'durationSeconds' => $duration,
            'url' => $directUrl,
        ];
    }

    /**
     * Extract task Ansible limit from top-level `limit` (v2.13) or `params.limit`
     * string / string-array (v2.20+). Rejects non-string array entries.
     *
     * @param array<string,mixed> $raw
     */
    private static function extractTaskLimit(array $raw): string
    {
        $top = $raw['limit'] ?? null;
        if (is_string($top) && trim($top) !== '') {
            return trim($top);
        }
        $params = is_array($raw['params'] ?? null) ? $raw['params'] : [];
        $paramLimit = $params['limit'] ?? null;
        if (is_string($paramLimit) && trim($paramLimit) !== '') {
            return trim($paramLimit);
        }
        if (is_array($paramLimit) && $paramLimit !== []) {
            $parts = [];
            foreach ($paramLimit as $item) {
                if (! is_string($item) || trim($item) === '') {
                    return '';
                }
                $parts[] = trim($item);
            }

            return implode(',', $parts);
        }

        return '';
    }
}
