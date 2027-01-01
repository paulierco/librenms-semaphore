<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use App\Models\Plugin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use RuntimeException;

/**
 * Manages Semaphore plugin settings stored in LibreNMS's native `plugins.settings`
 * JSON column with transparent fallback to `.env` (`config/semaphore.php`).
 *
 * API tokens are encrypted at rest with Laravel's Crypt facade and never echoed
 * back into HTML forms.
 */
final class SettingsService
{
    public const CACHE_KEY = 'semaphore.settings';
    public const CACHE_TTL_SECONDS = 300;

    public const BOOL_KEYS = [
        'allow_http',
        'device_tab',
        'overview_panel',
        'show_direct_link',
        'inventory_enabled',
        'manage_project',
        'manage_users',
        'require_maintenance',
        'exclude_in_maintenance',
        'allow_team_task_control',
        'allow_disruptive_schedules',
        'preflight_enforce',
        'preflight_ssh',
        'rbac_enabled',
        'read_only_mode',
        'read_only_pause_schedules',
        'redact_logs',
        'servicenow_require_ticket',
    ];

    public const INT_KEYS = [
        'timeout_seconds' => [2, 30, 10],
        'template_cache_seconds' => [0, 600, 60],
        'max_group_hosts' => [1, 200, 50],
        'auto_maintenance_minutes' => [0, 120, 0],
        'max_log_lines' => [100, 50000, 5000],
    ];

    public const STRING_KEYS = [
        'url',
        'project_id',
        'allowed_templates',
        'safe_dry_run_templates',
        'confirm_keywords',
        'target_field',
        'schedule_timezone',
        'allowed_git_refs',
        'preflight_rules',
        'ca_bundle',
        'servicenow_url',
        'servicenow_ticket_regex',
        'profile',
        'redundant_pairs',
        'notifications_format',
        'notifications_email_recipients',
        'notifications_events',
    ];

    /**
     * Load saved DB settings from `plugins.settings` and merge them into Laravel's
     * runtime `semaphore.*` config (leaving `.env` values intact for unset keys).
     */
    public static function hydrateConfig(?array $overrideSettings = null): void
    {
        $saved = $overrideSettings ?? self::loadRawDbSettings();
        $profile = strtolower(trim((string) ($saved['profile'] ?? config('semaphore.profile', 'custom'))));
        if ($profile !== '' && $profile !== OperationalProfileService::PROFILE_CUSTOM) {
            try {
                foreach (OperationalProfileService::settingsForProfile($profile) as $pk => $pv) {
                    config(["semaphore.{$pk}" => $pv]);
                }
            } catch (InvalidArgumentException) {
            }
        }
        if ($saved === []) {
            return;
        }

        $merged = self::resolveEffectiveConfig($saved, [
            'url' => (string) config('semaphore.url', ''),
            'token' => (string) config('semaphore.token', ''),
            'project_id' => (string) config('semaphore.project_id', '0'),
            'allow_http' => (bool) config('semaphore.allow_http', false),
            'timeout_seconds' => (int) config('semaphore.timeout_seconds', 10),
            'template_cache_seconds' => (int) config('semaphore.template_cache_seconds', 60),
            'device_tab' => (bool) config('semaphore.device_tab', true),
            'overview_panel' => (bool) config('semaphore.overview_panel', false),
            'allowed_templates' => (string) config('semaphore.allowed_templates', ''),
            'safe_dry_run_templates' => (string) config('semaphore.safe_dry_run_templates', ''),
            'confirm_keywords' => (string) config('semaphore.confirm_keywords', 'upgrade,firmware,reboot,reload,reset,wipe,factory'),
            'max_group_hosts' => (int) config('semaphore.max_group_hosts', 50),
            'show_direct_link' => (bool) config('semaphore.show_direct_link', true),
            'inventory_enabled' => (bool) config('semaphore.inventory_enabled', false),
            'target_field' => (string) config('semaphore.target_field', 'hostname'),
            'manage_project' => (bool) config('semaphore.manage_project', true),
            'manage_users' => (bool) config('semaphore.manage_users', true),
            'auto_maintenance_minutes' => SemaphorePolicy::validateMaintenanceMinutes(config('semaphore.auto_maintenance_minutes', 0)),
            'require_maintenance' => (bool) config('semaphore.require_maintenance', false),
            'exclude_in_maintenance' => (bool) config('semaphore.exclude_in_maintenance', false),
            'allow_team_task_control' => (bool) config('semaphore.allow_team_task_control', false),
            'allow_disruptive_schedules' => (bool) config('semaphore.allow_disruptive_schedules', false),
            'schedule_timezone' => (string) config('semaphore.schedule_timezone', 'UTC'),
            'max_log_lines' => max(100, min(50000, (int) config('semaphore.max_log_lines', 5000))),
            'allowed_git_refs' => (string) config('semaphore.allowed_git_refs', ''),
            'preflight_enforce' => (bool) config('semaphore.preflight_enforce', false),
            'preflight_ssh' => (bool) config('semaphore.preflight_ssh', false),
            'preflight_rules' => (string) config('semaphore.preflight_rules', ''),
            'rbac_enabled' => (bool) config('semaphore.rbac_enabled', false),
            'read_only_mode' => (bool) config('semaphore.read_only_mode', false),
            'read_only_pause_schedules' => (bool) config('semaphore.read_only_pause_schedules', false),
            'redact_logs' => (bool) config('semaphore.redact_logs', true),
            'ca_bundle' => (string) config('semaphore.ca_bundle', ''),
            'servicenow_require_ticket' => (bool) config('semaphore.servicenow_require_ticket', false),
            'servicenow_url' => (string) config('semaphore.servicenow_url', ''),
            'servicenow_ticket_regex' => (string) config('semaphore.servicenow_ticket_regex', '/\\ACHG[0-9]{6,10}\\z/i'),
            'notifications_webhook_url' => (string) config('semaphore.notifications_webhook_url', ''),
            'notifications_webhook_secret' => (string) config('semaphore.notifications_webhook_secret', ''),
            'notifications_format' => (string) config('semaphore.notifications_format', 'generic'),
            'notifications_email_recipients' => (string) config('semaphore.notifications_email_recipients', ''),
            'notifications_events' => (string) config('semaphore.notifications_events', ''),
        ]);

        foreach ($merged as $k => $v) {
            config(["semaphore.{$k}" => $v]);
        }
    }

    /**
     * Pure merge of DB settings over `.env` defaults (easily unit-testable without DB).
     *
     * @param array<string,mixed> $saved
     * @param array<string,mixed> $defaults
     * @param ?callable(string):string $decryptor
     * @return array<string,mixed>
     */
    public static function resolveEffectiveConfig(array $saved, array $defaults, ?callable $decryptor = null): array
    {
        $out = $defaults;
        foreach (self::STRING_KEYS as $key) {
            if (isset($saved[$key]) && is_string($saved[$key])) {
                $val = trim($saved[$key]);
                if ($key === 'url') {
                    $val = rtrim($val, '/');
                    if ($val !== '') {
                        $out[$key] = $val;
                    }
                } elseif ($key === 'project_id') {
                    if ($val !== '') {
                        $out[$key] = $val;
                    }
                } else {
                    $out[$key] = $val;
                }
            }
        }
        foreach (self::BOOL_KEYS as $key) {
            if (array_key_exists($key, $saved)) {
                $out[$key] = (bool) $saved[$key];
            }
        }
        foreach (self::INT_KEYS as $key => [$min, $max, $fallback]) {
            if (array_key_exists($key, $saved) && is_numeric($saved[$key])) {
                $out[$key] = $key === 'auto_maintenance_minutes'
                    ? SemaphorePolicy::validateMaintenanceMinutes($saved[$key])
                    : max($min, min($max, (int) $saved[$key]));
            }
        }
        if (! empty($saved['token_encrypted']) && is_string($saved['token_encrypted'])) {
            $plain = self::decryptToken($saved['token_encrypted'], $decryptor);
            if ($plain !== '') {
                $out['token'] = $plain;
            }
        }
        if (! empty($saved['notifications_webhook_url_encrypted']) && is_string($saved['notifications_webhook_url_encrypted'])) {
            $plainWebhookUrl = self::decryptToken($saved['notifications_webhook_url_encrypted'], $decryptor);
            if ($plainWebhookUrl !== '') {
                $out['notifications_webhook_url'] = rtrim($plainWebhookUrl, '/');
            }
        }
        if (! empty($saved['notifications_webhook_secret_encrypted']) && is_string($saved['notifications_webhook_secret_encrypted'])) {
            $plainSecret = self::decryptToken($saved['notifications_webhook_secret_encrypted'], $decryptor);
            if ($plainSecret !== '') {
                $out['notifications_webhook_secret'] = $plainSecret;
            }
        }

        return $out;
    }

    /**
     * Validate and normalize submitted form values into a safe `plugins.settings` array.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $existing
     * @param ?callable(string):string $encryptor
     * @return array<string,mixed>
     */
    public static function normalizeForSave(array $input, array $existing = [], ?callable $encryptor = null): array
    {
        $allowHttp = ! empty($input['allow_http']);
        $url = rtrim(trim((string) ($input['url'] ?? '')), '/');
        if ($url !== '') {
            $url = SemaphoreClient::validatedBaseUrl($url, $allowHttp);
        }

        $projectId = trim((string) ($input['project_id'] ?? ''));
        if ($projectId !== '' && strtolower($projectId) !== 'auto') {
            $ids = SemaphorePolicy::configuredProjectIds($projectId);
            if ($ids === []) {
                throw new InvalidArgumentException('Project ID must be a positive number (e.g. 1), comma-separated list (1,2), or "auto".');
            }
            $projectId = implode(',', $ids);
        } elseif (strtolower($projectId) === 'auto') {
            $projectId = 'auto';
        }

        $allowedTemplates = trim((string) ($input['allowed_templates'] ?? ''));
        if ($allowedTemplates !== '') {
            $tplIds = [];
            foreach (explode(',', $allowedTemplates) as $part) {
                $p = trim($part);
                if ($p === '') {
                    continue;
                }
                if (! ctype_digit($p) || (int) $p <= 0) {
                    throw new InvalidArgumentException("Invalid template ID in allowlist: {$p}");
                }
                $tplIds[(int) $p] = true;
            }
            $allowedTemplates = implode(',', array_keys($tplIds));
        }

        $safeDryRunTemplates = trim((string) ($input['safe_dry_run_templates'] ?? ''));
        if ($safeDryRunTemplates !== '') {
            $safeIds = [];
            foreach (explode(',', $safeDryRunTemplates) as $part) {
                $p = trim($part);
                if ($p === '') {
                    continue;
                }
                if (! ctype_digit($p) || (int) $p <= 0) {
                    throw new InvalidArgumentException("Invalid template ID in safe dry-run list: {$p}");
                }
                $safeIds[(int) $p] = true;
            }
            $safeDryRunTemplates = implode(',', array_keys($safeIds));
        }

        $confirmKeywords = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', (string) ($input['confirm_keywords'] ?? '')));
        $targetField = strtolower(trim((string) ($input['target_field'] ?? 'hostname')));
        if (! in_array($targetField, ['hostname', 'ip'], true)) {
            $targetField = 'hostname';
        }

        $scheduleTimezone = trim((string) ($input['schedule_timezone'] ?? 'UTC')) ?: 'UTC';
        try {
            new \DateTimeZone($scheduleTimezone);
        } catch (\Throwable) {
            throw new InvalidArgumentException("Invalid schedule timezone: {$scheduleTimezone}");
        }

        $allowedGitRefs = trim((string) ($input['allowed_git_refs'] ?? ''));
        if ($allowedGitRefs !== '') {
            $refPatterns = [];
            foreach (explode(',', $allowedGitRefs) as $part) {
                $p = trim($part);
                if ($p === '') {
                    continue;
                }
                if (! preg_match('/\A[A-Za-z0-9._\/\*?-]{1,120}\z/', $p)) {
                    throw new InvalidArgumentException("Invalid Git ref allowlist pattern: {$p}");
                }
                $refPatterns[$p] = true;
            }
            $allowedGitRefs = implode(',', array_keys($refPatterns));
        }

        $saved = [
            'url' => $url,
            'project_id' => $projectId,
            'allow_http' => $allowHttp,
            'timeout_seconds' => max(2, min(30, (int) ($input['timeout_seconds'] ?? 10))),
            'template_cache_seconds' => max(0, min(600, (int) ($input['template_cache_seconds'] ?? 60))),
            'device_tab' => ! empty($input['device_tab']),
            'overview_panel' => ! empty($input['overview_panel']),
            'allowed_templates' => $allowedTemplates,
            'safe_dry_run_templates' => $safeDryRunTemplates,
            'confirm_keywords' => $confirmKeywords,
            'max_group_hosts' => max(1, min(200, (int) ($input['max_group_hosts'] ?? 50))),
            'show_direct_link' => ! empty($input['show_direct_link']),
            'inventory_enabled' => ! empty($input['inventory_enabled']),
            'target_field' => $targetField,
            'manage_project' => ! empty($input['manage_project']),
            'manage_users' => ! empty($input['manage_users']),
            'auto_maintenance_minutes' => SemaphorePolicy::validateMaintenanceMinutes($input['auto_maintenance_minutes'] ?? 0),
            'require_maintenance' => ! empty($input['require_maintenance']),
            'exclude_in_maintenance' => ! empty($input['exclude_in_maintenance']),
            'allow_team_task_control' => ! empty($input['allow_team_task_control']),
            'allow_disruptive_schedules' => ! empty($input['allow_disruptive_schedules']),
            'schedule_timezone' => $scheduleTimezone,
            'max_log_lines' => max(100, min(50000, (int) ($input['max_log_lines'] ?? 5000))),
            'allowed_git_refs' => $allowedGitRefs,
            'preflight_enforce' => ! empty($input['preflight_enforce']),
            'preflight_ssh' => ! empty($input['preflight_ssh']),
            'preflight_rules' => trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', (string) ($input['preflight_rules'] ?? ''))),
            'rbac_enabled' => ! empty($input['rbac_enabled']),
            'read_only_mode' => ! empty($input['read_only_mode']),
            'read_only_pause_schedules' => ! empty($input['read_only_pause_schedules']),
            'redact_logs' => ! array_key_exists('redact_logs', $input) || ! empty($input['redact_logs']),
            'ca_bundle' => trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', (string) ($input['ca_bundle'] ?? ''))),
            'servicenow_require_ticket' => ! empty($input['servicenow_require_ticket']),
            'servicenow_url' => rtrim(trim((string) ($input['servicenow_url'] ?? '')), '/'),
            'servicenow_ticket_regex' => trim((string) ($input['servicenow_ticket_regex'] ?? '/\\ACHG[0-9]{6,10}\\z/i')) ?: '/\\ACHG[0-9]{6,10}\\z/i',
            'notifications_format' => NotificationService::normalizeFormat((string) ($input['notifications_format'] ?? 'generic')),
            'notifications_email_recipients' => implode(', ', NotificationService::parseRecipients((string) ($input['notifications_email_recipients'] ?? ''))),
            'notifications_events' => implode(',', NotificationService::parseEnabledEvents(
                is_array($input['notifications_events'] ?? null)
                    ? implode(',', array_map('strval', $input['notifications_events']))
                    : (string) ($input['notifications_events'] ?? '')
            )),
        ];

        $clearNotifUrl = ! empty($input['clear_notifications_webhook_url']);
        $newNotifUrl = trim((string) ($input['notifications_webhook_url'] ?? ''));
        if ($clearNotifUrl) {
            // Explicitly cleared; falls back to .env if set.
        } elseif ($newNotifUrl !== '') {
            $validatedUrl = NotificationService::validateWebhookUrl($newNotifUrl, $allowHttp);
            $saved['notifications_webhook_url_encrypted'] = self::encryptToken($validatedUrl, $encryptor);
        } elseif (! empty($existing['notifications_webhook_url_encrypted']) && is_string($existing['notifications_webhook_url_encrypted'])) {
            $saved['notifications_webhook_url_encrypted'] = $existing['notifications_webhook_url_encrypted'];
        }

        $clearNotifSecret = ! empty($input['clear_notifications_secret']);
        $newNotifSecret = trim((string) ($input['notifications_webhook_secret'] ?? ''));
        if ($clearNotifSecret) {
            // Explicitly cleared; falls back to .env if set.
        } elseif ($newNotifSecret !== '') {
            $saved['notifications_webhook_secret_encrypted'] = self::encryptToken($newNotifSecret, $encryptor);
        } elseif (! empty($existing['notifications_webhook_secret_encrypted']) && is_string($existing['notifications_webhook_secret_encrypted'])) {
            $saved['notifications_webhook_secret_encrypted'] = $existing['notifications_webhook_secret_encrypted'];
        }

        $clearToken = ! empty($input['clear_token']);
        $newToken = trim((string) ($input['token'] ?? ''));
        if ($clearToken) {
            // Explicitly cleared; falls back to .env if set.
        } elseif ($newToken !== '') {
            $saved['token_encrypted'] = self::encryptToken($newToken, $encryptor);
        } elseif (! empty($existing['token_encrypted']) && is_string($existing['token_encrypted'])) {
            $saved['token_encrypted'] = $existing['token_encrypted'];
        }

        return $saved;
    }

    /** @var list<string> Warnings generated during the most recent save() call. */
    private array $lastSaveWarnings = [];

    /** @return list<string> */
    public function lastSaveWarnings(): array
    {
        return $this->lastSaveWarnings;
    }

    /**
     * Save validated settings into LibreNMS's `plugins.settings` column and refresh runtime config.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function save(array $input): array
    {
        $this->lastSaveWarnings = [];
        $plugin = Plugin::query()->where('plugin_name', SemaphoreServiceProvider::NAME)->first();
        if ($plugin === null) {
            throw new RuntimeException('Semaphore plugin record was not found in the LibreNMS plugins table.');
        }

        $existing = is_array($plugin->settings) ? $plugin->settings : [];
        $normalized = self::normalizeForSave($input, $existing);

        // Preserve any previously paused schedule IDs across saves.
        if (isset($existing['paused_schedule_ids']) && is_array($existing['paused_schedule_ids'])) {
            $normalized['paused_schedule_ids'] = $existing['paused_schedule_ids'];
        }

        $wasReadOnly = ! empty($existing['read_only_mode']);
        $isReadOnly = ! empty($normalized['read_only_mode']);
        $pauseSchedules = ! empty($normalized['read_only_pause_schedules']);
        if (! $wasReadOnly && $isReadOnly && $pauseSchedules) {
            $pauseErrors = [];
            $newlyPaused = self::pauseActiveSchedulesForReadOnly(null, $pauseErrors);
            $merged = is_array($normalized['paused_schedule_ids'] ?? null) ? $normalized['paused_schedule_ids'] : [];
            foreach ($newlyPaused as $pid => $ids) {
                $existingIds = is_array($merged[$pid] ?? null) ? array_map('intval', $merged[$pid]) : [];
                $merged[$pid] = array_values(array_unique(array_merge($existingIds, $ids)));
            }
            if ($merged !== []) {
                $normalized['paused_schedule_ids'] = $merged;
            }
            if ($pauseErrors !== []) {
                $this->lastSaveWarnings = array_merge($this->lastSaveWarnings, $pauseErrors);
            }
        } elseif ($wasReadOnly && ! $isReadOnly && ! empty($normalized['paused_schedule_ids'])) {
            $restoreErrors = [];
            $remaining = self::restorePausedSchedules($normalized['paused_schedule_ids'], null, $restoreErrors);
            if ($remaining !== []) {
                $normalized['paused_schedule_ids'] = $remaining;
            } else {
                unset($normalized['paused_schedule_ids']);
            }
            if ($restoreErrors !== []) {
                $this->lastSaveWarnings = array_merge($this->lastSaveWarnings, $restoreErrors);
            }
        }

        $plugin->settings = $normalized;
        $plugin->save();

        self::clearCache();
        self::hydrateConfig($normalized);

        return $normalized;
    }

    /**
     * Pause ALL active Semaphore schedules in configured project(s) when read-only mode
     * is enabled via the UI with `SEMAPHORE_READ_ONLY_PAUSE_SCHEDULES=true`.
     *
     * @param ?list<string> $errors Populated with per-project / per-schedule failure messages
     * @return array<int,list<int>> project_id => list of schedule IDs paused by this plugin
     */
    public static function pauseActiveSchedulesForReadOnly(?TaskService $taskService = null, ?array &$errors = null): array
    {
        $paused = [];
        $errs = [];
        try {
            $service = $taskService ?? app(TaskService::class);
            $projectIds = SemaphorePolicy::configuredProjectIds();
            if ($projectIds === [] && SemaphorePolicy::isAutoProjects()) {
                foreach ($service->projects() as $p) {
                    $pid = (int) ($p['id'] ?? 0);
                    if ($pid > 0) {
                        $projectIds[] = $pid;
                    }
                }
            }
            foreach ($projectIds as $pid) {
                try {
                    $schedules = $service->schedules([], $pid);
                } catch (\Throwable $e) {
                    $errs[] = "Failed to list schedules in project #{$pid}: {$e->getMessage()}";
                    continue;
                }
                foreach ($schedules as $s) {
                    $sid = (int) ($s['id'] ?? 0);
                    if ($sid <= 0 || empty($s['active'])) {
                        continue;
                    }
                    try {
                        $service->setScheduleActive($sid, false, $pid);
                        $paused[$pid][] = $sid;
                    } catch (\Throwable $e) {
                        $errs[] = "Failed to pause schedule #{$sid} in project #{$pid}: {$e->getMessage()}";
                    }
                }
            }
        } catch (\Throwable $e) {
            $errs[] = "Failed to pause Semaphore schedules: {$e->getMessage()}";
        }
        if ($errors !== null) {
            $errors = $errs;
        }

        return $paused;
    }

    /**
     * Re-enable the schedule IDs that were paused when read-only mode was enabled.
     * NEVER discards schedule IDs that failed to restore — returns them so callers keep them.
     *
     * @param array<int|string,list<int>> $pausedByProject
     * @param ?list<string> $errors Populated with per-schedule failure messages
     * @return array<int,list<int>> Remaining (unrestored) schedule IDs keyed by project_id
     */
    public static function restorePausedSchedules(array $pausedByProject, ?TaskService $taskService = null, ?array &$errors = null): array
    {
        $remaining = [];
        $errs = [];
        try {
            $service = $taskService ?? app(TaskService::class);
            foreach ($pausedByProject as $pid => $ids) {
                $projectId = (int) $pid;
                if ($projectId <= 0 || ! is_array($ids)) {
                    continue;
                }
                foreach ($ids as $sid) {
                    $schedId = (int) $sid;
                    if ($schedId <= 0) {
                        continue;
                    }
                    try {
                        $service->setScheduleActive($schedId, true, $projectId);
                    } catch (\Throwable $e) {
                        $remaining[$projectId][] = $schedId;
                        $errs[] = "Failed to restore schedule #{$schedId} in project #{$projectId}: {$e->getMessage()}";
                    }
                }
            }
        } catch (\Throwable $e) {
            // Retain all IDs if the TaskService itself could not be initialized.
            foreach ($pausedByProject as $pid => $ids) {
                $projectId = (int) $pid;
                if ($projectId > 0 && is_array($ids) && $ids !== []) {
                    $remaining[$projectId] = array_values(array_unique(array_map('intval', $ids)));
                }
            }
            $errs[] = "Failed to restore paused Semaphore schedules: {$e->getMessage()}";
        }
        if ($errors !== null) {
            $errors = $errs;
        }

        return $remaining;
    }

    /** Clear all DB overrides so `.env` defaults apply again. */
    public function resetToEnv(): void
    {
        $plugin = Plugin::query()->where('plugin_name', SemaphoreServiceProvider::NAME)->first();
        if ($plugin !== null) {
            $plugin->settings = [];
            $plugin->save();
        }
        self::clearCache();
    }

    /** Clear the cached raw `plugins.settings` payload. */
    public static function clearCache(): void
    {
        try {
            if (class_exists(Cache::class)) {
                Cache::forget(self::CACHE_KEY);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Build the safe view model for the Settings form (never exposes plaintext API token).
     *
     * @return array<string,mixed>
     */
    /** @return array<int,array<int,array{name:string,playbook:string}>> */
    private function templateMetadataForPolicies(array $policies): array
    {
        $projectIds = [];
        foreach ($policies as $policy) {
            $projectId = (int) ($policy['project_id'] ?? 0);
            if ($projectId > 0) {
                $projectIds[$projectId] = true;
            }
        }
        if ($projectIds === []) {
            return [];
        }

        $metadata = [];
        try {
            $client = app(SemaphoreClient::class);
            foreach (array_keys($projectIds) as $projectId) {
                try {
                    $rows = $client->get("project/{$projectId}/templates");
                } catch (\Throwable) {
                    continue;
                }
                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $templateId = (int) ($row['id'] ?? 0);
                    if ($templateId <= 0) {
                        continue;
                    }
                    $metadata[$projectId][$templateId] = [
                        'name' => trim((string) ($row['name'] ?? '')),
                        'playbook' => trim((string) ($row['playbook'] ?? '')),
                    ];
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return $metadata;
    }

    /** @return list<array{project_id:int,project_name:string,id:int,name:string,playbook:string}> */
    private function availableTemplates(): array
    {
        $configuredIds = SemaphorePolicy::configuredProjectIds();
        $isAuto = SemaphorePolicy::isAutoProjects();
        try {
            $client = app(SemaphoreClient::class);
        } catch (\Throwable) {
            return [];
        }

        $projects = [];
        foreach ($configuredIds as $projectId) {
            $projects[$projectId] = "Project #{$projectId}";
        }
        try {
            $rows = $client->get('projects');
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $projectId = (int) ($row['id'] ?? 0);
                if ($projectId <= 0) {
                    continue;
                }
                if (! $isAuto && ! in_array($projectId, $configuredIds, true)) {
                    continue;
                }
                $projects[$projectId] = trim((string) ($row['name'] ?? '')) ?: "Project #{$projectId}";
            }
        } catch (\Throwable) {
            // Fall back to configured project IDs below.
        }

        $templates = [];
        foreach ($projects as $projectId => $projectName) {
            try {
                $rows = $client->get("project/{$projectId}/templates");
            } catch (\Throwable) {
                continue;
            }
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $templateId = (int) ($row['id'] ?? 0);
                if ($templateId <= 0) {
                    continue;
                }
                $templates[] = [
                    'project_id' => $projectId,
                    'project_name' => $projectName,
                    'id' => $templateId,
                    'name' => trim((string) ($row['name'] ?? '')) ?: "Template #{$templateId}",
                    'playbook' => trim((string) ($row['playbook'] ?? '')),
                ];
            }
        }
        usort($templates, static fn (array $a, array $b): int => [$a['project_id'], strtolower($a['name']), $a['id']]
            <=> [$b['project_id'], strtolower($b['name']), $b['id']]);

        return $templates;
    }

    public function viewData(?object $user = null): array
    {
        $dbSettings = self::loadRawDbSettings();
        $hasDbToken = ! empty($dbSettings['token_encrypted']);
        $hasEnvToken = ! $hasDbToken && trim((string) config('semaphore.token', '')) !== '';
        $hasDbNotifUrl = ! empty($dbSettings['notifications_webhook_url_encrypted']);
        $rawNotifUrl = trim((string) config('semaphore.notifications_webhook_url', ''));
        $hasEnvNotifUrl = ! $hasDbNotifUrl && $rawNotifUrl !== '';
        $hasDbNotifSecret = ! empty($dbSettings['notifications_webhook_secret_encrypted']);
        $hasEnvNotifSecret = ! $hasDbNotifSecret && trim((string) config('semaphore.notifications_webhook_secret', '')) !== '';
        $templatePolicies = app(TemplatePolicyStore::class)->all();

        return [
            'values' => [
                'url' => (string) config('semaphore.url', ''),
                'project_id' => (string) config('semaphore.project_id', '0'),
                'allow_http' => (bool) config('semaphore.allow_http', false),
                'timeout_seconds' => (int) config('semaphore.timeout_seconds', 10),
                'template_cache_seconds' => (int) config('semaphore.template_cache_seconds', 60),
                'device_tab' => (bool) config('semaphore.device_tab', true),
                'overview_panel' => (bool) config('semaphore.overview_panel', false),
                'allowed_templates' => (string) config('semaphore.allowed_templates', ''),
                'safe_dry_run_templates' => (string) config('semaphore.safe_dry_run_templates', ''),
                'confirm_keywords' => (string) config('semaphore.confirm_keywords', 'upgrade,firmware,reboot,reload,reset,wipe,factory'),
                'max_group_hosts' => (int) config('semaphore.max_group_hosts', 50),
                'show_direct_link' => (bool) config('semaphore.show_direct_link', true),
                'inventory_enabled' => (bool) config('semaphore.inventory_enabled', false),
                'target_field' => (string) config('semaphore.target_field', 'hostname'),
                'manage_project' => (bool) config('semaphore.manage_project', false),
                'manage_users' => (bool) config('semaphore.manage_users', false),
                'auto_maintenance_minutes' => SemaphorePolicy::validateMaintenanceMinutes(config('semaphore.auto_maintenance_minutes', 0)),
                'require_maintenance' => (bool) config('semaphore.require_maintenance', false),
                'exclude_in_maintenance' => (bool) config('semaphore.exclude_in_maintenance', false),
                'allow_team_task_control' => (bool) config('semaphore.allow_team_task_control', false),
                'allow_disruptive_schedules' => (bool) config('semaphore.allow_disruptive_schedules', false),
                'schedule_timezone' => (string) config('semaphore.schedule_timezone', 'UTC'),
                'max_log_lines' => max(100, min(50000, (int) config('semaphore.max_log_lines', 5000))),
                'allowed_git_refs' => (string) config('semaphore.allowed_git_refs', ''),
                'preflight_enforce' => (bool) config('semaphore.preflight_enforce', false),
                'preflight_ssh' => (bool) config('semaphore.preflight_ssh', false),
                'preflight_rules' => (string) config('semaphore.preflight_rules', ''),
                'rbac_enabled' => (bool) config('semaphore.rbac_enabled', false),
                'read_only_mode' => (bool) config('semaphore.read_only_mode', false),
                'read_only_pause_schedules' => (bool) config('semaphore.read_only_pause_schedules', false),
                'redact_logs' => (bool) config('semaphore.redact_logs', true),
                'ca_bundle' => (string) config('semaphore.ca_bundle', ''),
                'servicenow_require_ticket' => (bool) config('semaphore.servicenow_require_ticket', false),
                'servicenow_url' => (string) config('semaphore.servicenow_url', ''),
                'servicenow_ticket_regex' => (string) config('semaphore.servicenow_ticket_regex', '/\\ACHG[0-9]{6,10}\\z/i'),
                'notifications_format' => NotificationService::normalizeFormat((string) config('semaphore.notifications_format', 'generic')),
                'notifications_email_recipients' => (string) config('semaphore.notifications_email_recipients', ''),
                'notifications_events' => NotificationService::parseEnabledEvents((string) config('semaphore.notifications_events', '')),
            ],
            'hasDbSettings' => $dbSettings !== [],
            'hasDbToken' => $hasDbToken,
            'hasEnvToken' => $hasEnvToken,
            'tokenSource' => $hasDbToken ? 'database (encrypted)' : ($hasEnvToken ? '.env' : 'not set'),
            'hasDbNotificationsWebhookUrl' => $hasDbNotifUrl,
            'notificationsWebhookUrlSource' => $hasDbNotifUrl ? 'database (encrypted)' : ($hasEnvNotifUrl ? '.env' : 'not set'),
            'notificationsWebhookUrlMasked' => NotificationService::maskWebhookUrl($rawNotifUrl),
            'hasDbNotificationsSecret' => $hasDbNotifSecret,
            'notificationsSecretSource' => $hasDbNotifSecret ? 'database (encrypted)' : ($hasEnvNotifSecret ? '.env' : 'not set'),
            'notificationDeliveries' => app(NotificationService::class)->recentDeliveries(20),
            'templatePolicies' => $templatePolicies,
            'templatePolicyMeta' => $this->templateMetadataForPolicies($templatePolicies),
            'availableTemplates' => $this->availableTemplates(),
            'availableUsers' => $this->availableUsers(),
            'rbacRoles' => app(AutomationRbacService::class)->all(),
            'waitingApprovalsCount' => $this->waitingApprovalsCount($user),
            'diagnostics' => $this->diagnostics(),
        ];
    }

    /**
     * Load LibreNMS users for the RBAC role picker dropdown (non-sensitive fields only).
     *
     * @return list<array{user_id:int,username:string,realname:string}>
     */
    private function availableUsers(): array
    {
        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('users')) {
                return [];
            }
            $rows = \Illuminate\Support\Facades\DB::table('users')
                ->orderBy('username')
                ->limit(250)
                ->get(['user_id', 'username', 'realname']);
            $out = [];
            foreach ($rows as $row) {
                $out[] = [
                    'user_id' => (int) ($row->user_id ?? 0),
                    'username' => (string) ($row->username ?? ''),
                    'realname' => (string) ($row->realname ?? ''),
                ];
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    private function waitingApprovalsCount(?object $user = null): int
    {
        try {
            $effectiveUser = $user;
            if ($effectiveUser === null && function_exists('auth')) {
                $effectiveUser = auth()->user();
            }
            $userId = is_object($effectiveUser) ? (int) ($effectiveUser->user_id ?? $effectiveUser->id ?? 0) : 0;
            $isGlobalAdmin = is_object($effectiveUser) && ! empty($effectiveUser->exists)
                ? \Illuminate\Support\Facades\Gate::forUser($effectiveUser)->allows('plugin.admin')
                : \Illuminate\Support\Facades\Gate::allows('plugin.admin');
            $rbacRole = $userId > 0 ? app(AutomationRbacService::class)->findForUser($userId) : null;
            $canApprove = $isGlobalAdmin || (
                $rbacRole !== null
                && AutomationRbacService::evaluate((string) $rbacRole['role'], 'approve_changes')['decision'] === 'allow'
            );
            if (! $canApprove) {
                return 0;
            }

            return app(ChangeApprovalService::class)->waitingCountForApprover(
                $userId,
                null,
                $isGlobalAdmin,
                $rbacRole,
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Non-secret runtime diagnostics summary for Settings -> Diagnostics.
     *
     * @return array<string,mixed>
     */
    private function diagnostics(): array
    {
        $lastTick = '';
        $tickAgeMinutes = null;
        try {
            $rawTick = \Illuminate\Support\Facades\Cache::get('semaphore.last_rollout_tick_at');
            if (is_string($rawTick) && $rawTick !== '') {
                $lastTick = $rawTick;
                $ts = strtotime($rawTick);
                if ($ts !== false) {
                    $tickAgeMinutes = (int) floor((time() - $ts) / 60);
                }
            }
        } catch (\Throwable) {
        }

        $lockHealth = ['status' => 'unknown', 'backend' => 'unknown', 'detail' => ''];
        try {
            $lockHealth = app(DeviceLockService::class)->health();
        } catch (\Throwable) {
        }

        $activeLocks = 0;
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable(DeviceLockService::TABLE)) {
                $activeLocks = (int) \Illuminate\Support\Facades\DB::table(DeviceLockService::TABLE)
                    ->where('expires_at', '>', time())
                    ->count();
            }
        } catch (\Throwable) {
        }

        return [
            'php_version' => PHP_VERSION,
            'configured' => SemaphoreServiceProvider::isConfigured(),
            'url_scheme' => strtolower((string) (parse_url((string) config('semaphore.url', ''), PHP_URL_SCHEME) ?: '')),
            'allow_http' => (bool) config('semaphore.allow_http', false),
            'read_only_mode' => (bool) config('semaphore.read_only_mode', false),
            'auto_validation' => (bool) config('semaphore.auto_validation', true),
            'reports_configured' => trim((string) config('semaphore.reports_token', '')) !== '',
            'servicenow_configured' => trim((string) config('semaphore.servicenow_url', '')) !== '',
            'notifications_webhook_configured' => trim((string) config('semaphore.notifications_webhook_url', '')) !== '',
            'notifications_webhook_host' => NotificationService::webhookHost((string) config('semaphore.notifications_webhook_url', '')),
            'notifications_secret_configured' => trim((string) config('semaphore.notifications_webhook_secret', '')) !== '',
            'notifications_email_configured' => NotificationService::parseRecipients((string) config('semaphore.notifications_email_recipients', '')) !== [],
            'lock_health' => $lockHealth,
            'active_locks' => $activeLocks,
            'last_rollout_tick_at' => $lastTick,
            'tick_age_minutes' => $tickAgeMinutes,
            'tick_stale' => $tickAgeMinutes === null || $tickAgeMinutes > 5,
        ];
    }

    /**
     * Test connectivity against a Semaphore URL + token (returning version and project list).
     *
     * @return array{version:string,ansible:string,projects:list<array{id:int,name:string}>}
     */
    public function testConnection(string $url, bool $allowHttp, ?string $tokenOverride = null): array
    {
        $base = SemaphoreClient::validatedBaseUrl($url, $allowHttp);
        $savedUrl = trim((string) config('semaphore.url', ''));
        $savedBase = $savedUrl !== '' ? rtrim($savedUrl, '/') : '';
        $token = trim((string) ($tokenOverride ?? ''));
        if ($token === '') {
            // Only reuse the stored token when testing the exact same saved URL (prevents token exfiltration/SSRF).
            if ($savedBase === '' || $base !== $savedBase) {
                throw new InvalidArgumentException('Enter the Semaphore API token when testing a new URL (the saved token is only sent to the saved URL).');
            }
            $token = trim((string) config('semaphore.token', ''));
        }
        if ($token === '') {
            throw new InvalidArgumentException('Enter a Semaphore API token (or save one first) to test the connection.');
        }

        $timeout = max(2, min(15, (int) config('semaphore.timeout_seconds', 10)));
        $options = ['allow_redirects' => false];
        $caBundle = trim((string) config('semaphore.ca_bundle', ''));
        if ($caBundle !== '') {
            if (! is_readable($caBundle)) {
                throw new InvalidArgumentException("Configured SEMAPHORE_CA_BUNDLE is missing or unreadable: {$caBundle}");
            }
            $options['verify'] = $caBundle;
        }
        $http = Http::acceptJson()->withToken($token)->withOptions($options)->timeout($timeout)->connectTimeout(min(5, $timeout));

        $projResp = $http->get($base.'/api/projects');
        if (! $projResp->successful()) {
            throw new RuntimeException("Semaphore API returned HTTP {$projResp->status()} on /api/projects.");
        }
        $rawProjects = $projResp->json();
        $projects = [];
        if (is_array($rawProjects)) {
            foreach ($rawProjects as $p) {
                if (! is_array($p)) {
                    continue;
                }
                $id = (int) ($p['id'] ?? 0);
                if ($id > 0) {
                    $projects[] = ['id' => $id, 'name' => trim((string) ($p['name'] ?? "Project #{$id}"))];
                }
            }
        }

        $version = '';
        $ansible = '';
        try {
            $infoResp = $http->get($base.'/api/info');
            if ($infoResp->successful() && is_array($infoResp->json())) {
                $info = $infoResp->json();
                $version = trim((string) ($info['version'] ?? ''));
                $ansible = trim((string) ($info['ansible'] ?? ''));
            }
        } catch (\Throwable) {
            // /api/info is optional on older Semaphore builds.
        }

        return ['version' => $version, 'ansible' => $ansible, 'projects' => $projects];
    }

    /** @return array<string,mixed> */
    public static function loadRawDbSettings(): array
    {
        try {
            $loader = static function (): array {
                if (! class_exists(Plugin::class)) {
                    return [];
                }
                $settings = Plugin::query()->where('plugin_name', SemaphoreServiceProvider::NAME)->value('settings');

                return is_array($settings) ? $settings : [];
            };

            if (class_exists(Cache::class)) {
                $cached = Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, $loader);

                return is_array($cached) ? $cached : [];
            }

            return $loader();
        } catch (\Throwable) {
            return [];
        }
    }

    private static function encryptToken(string $plain, ?callable $encryptor = null): string
    {
        if ($encryptor !== null) {
            return (string) $encryptor($plain);
        }

        return Crypt::encryptString($plain);
    }

    private static function decryptToken(string $cipher, ?callable $decryptor = null): string
    {
        try {
            if ($decryptor !== null) {
                return trim((string) $decryptor($cipher));
            }

            return trim((string) Crypt::decryptString($cipher));
        } catch (\Throwable) {
            return '';
        }
    }
}
