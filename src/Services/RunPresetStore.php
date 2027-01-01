<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/**
 * Storage for personal and team-shared saved run presets (Finding B2).
 * Running a preset ALWAYS goes through the normal run flow & Review step;
 * a preset is never an approval or guard bypass.
 */
class RunPresetStore
{
    public const TABLE = 'semaphore_run_presets';

    private static bool $tableChecked = false;

    public static function resetTableCheckCache(): void
    {
        self::$tableChecked = false;
    }

    public function ensureTable(): bool
    {
        if (self::$tableChecked) {
            return true;
        }
        try {
            if (! Schema::hasTable(self::TABLE)) {
                Log::warning('Semaphore plugin: table missing — run php artisan migrate', ['table' => self::TABLE]);

                return false;
            }
            self::$tableChecked = true;

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: semaphore_run_presets table unavailable', ['exception' => get_class($e)]);

            return false;
        }
    }

    /**
     * List presets visible to $userId (own personal presets + all shared presets).
     *
     * @return list<array<string,mixed>>
     */
    public function listVisible(int $userId, ?int $projectId = null, ?int $templateId = null, int $limit = 50): array
    {
        if (! $this->ensureTable()) {
            return [];
        }
        $q = DB::table(self::TABLE)
            ->where(static function ($w) use ($userId): void {
                $w->where('is_shared', true);
                if ($userId > 0) {
                    $w->orWhere('user_id', $userId);
                }
            })
            ->orderByDesc('is_shared')
            ->orderBy('name')
            ->limit(max(1, min(200, $limit)));

        if ($projectId !== null && $projectId > 0) {
            $q->where('project_id', $projectId);
        }
        if ($templateId !== null && $templateId > 0) {
            $q->where('template_id', $templateId);
        }

        $out = [];
        foreach ($q->get() as $row) {
            $out[] = $this->hydrate($row);
        }

        return $out;
    }

    /** @return ?array<string,mixed> */
    public function find(int $id): ?array
    {
        if ($id <= 0 || ! $this->ensureTable()) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('id', $id)->first();

        return $row !== null ? $this->hydrate($row) : null;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function create(array $data, int $userId, string $username, bool $canManageShared): array
    {
        if (! $this->ensureTable()) {
            throw new RuntimeException('Run presets table is unavailable — run php artisan migrate.');
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Preset name is required.');
        }
        $templateId = (int) ($data['template_id'] ?? 0);
        if ($templateId <= 0) {
            throw new InvalidArgumentException('A valid template ID is required for a preset.');
        }
        $isShared = ! empty($data['is_shared']);
        if ($isShared && ! $canManageShared) {
            throw new InvalidArgumentException('Sharing a preset with the team requires manage_project permission.');
        }

        $targetMode = strtolower(trim((string) ($data['target_mode'] ?? 'adhoc')));
        if (! in_array($targetMode, ['device', 'group', 'adhoc'], true)) {
            $targetMode = 'adhoc';
        }
        $deviceIds = array_values(array_unique(array_filter(
            array_map('intval', is_array($data['device_ids'] ?? null) ? $data['device_ids'] : []),
            static fn (int $id): bool => $id > 0
        )));
        $survey = is_array($data['survey'] ?? null) ? $data['survey'] : [];
        $now = now();

        $id = (int) DB::table(self::TABLE)->insertGetId([
            'project_id' => max(0, (int) ($data['project_id'] ?? 0)),
            'template_id' => $templateId,
            'name' => substr($name, 0, 120),
            'is_shared' => $isShared,
            'user_id' => $userId,
            'username' => substr($username, 0, 100),
            'target_mode' => $targetMode,
            'group_id' => ! empty($data['group_id']) ? (int) $data['group_id'] : null,
            'device_ids_json' => $deviceIds !== [] ? json_encode($deviceIds) : null,
            'survey_json' => $survey !== [] ? json_encode($survey, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'tags' => substr(trim((string) ($data['tags'] ?? '')), 0, 200),
            'skip_tags' => substr(trim((string) ($data['skip_tags'] ?? '')), 0, 200),
            'git_branch' => substr(trim((string) ($data['git_branch'] ?? '')), 0, 120),
            'dry_run' => ! empty($data['dry_run']),
            'diff' => ! empty($data['diff']),
            'maintenance_minutes' => SemaphorePolicy::validateMaintenanceMinutes($data['maintenance_minutes'] ?? 0),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->find($id) ?? ['id' => $id, 'name' => $name];
    }

    public function delete(int $id, int $actorUserId, bool $canManageShared): bool
    {
        $existing = $this->find($id);
        if ($existing === null) {
            return false;
        }
        $isOwner = $actorUserId > 0 && (int) $existing['user_id'] === $actorUserId;
        if (! empty($existing['is_shared'])) {
            if (! $canManageShared) {
                throw new InvalidArgumentException('Deleting a shared preset requires manage_project permission.');
            }
        } elseif (! $isOwner && ! $canManageShared) {
            throw new InvalidArgumentException('You can only delete your own personal presets.');
        }

        return DB::table(self::TABLE)->where('id', $id)->delete() > 0;
    }

    /** @return array<string,mixed> */
    private function hydrate(object $row): array
    {
        $deviceIds = is_string($row->device_ids_json ?? null) ? (json_decode($row->device_ids_json, true) ?: []) : [];
        $survey = is_string($row->survey_json ?? null) ? (json_decode($row->survey_json, true) ?: []) : [];

        return [
            'id' => (int) ($row->id ?? 0),
            'project_id' => (int) ($row->project_id ?? 0),
            'template_id' => (int) ($row->template_id ?? 0),
            'name' => (string) ($row->name ?? ''),
            'is_shared' => ! empty($row->is_shared),
            'user_id' => (int) ($row->user_id ?? 0),
            'username' => (string) ($row->username ?? ''),
            'target_mode' => (string) ($row->target_mode ?? 'adhoc'),
            'group_id' => isset($row->group_id) ? (int) $row->group_id : null,
            'device_ids' => is_array($deviceIds) ? array_values(array_map('intval', $deviceIds)) : [],
            'survey' => is_array($survey) ? $survey : [],
            'tags' => (string) ($row->tags ?? ''),
            'skip_tags' => (string) ($row->skip_tags ?? ''),
            'git_branch' => (string) ($row->git_branch ?? ''),
            'dry_run' => ! empty($row->dry_run),
            'diff' => ! empty($row->diff),
            'maintenance_minutes' => (int) ($row->maintenance_minutes ?? 0),
            'created_at' => (string) ($row->created_at ?? ''),
        ];
    }
}
