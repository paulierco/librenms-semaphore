<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Persistent storage for Automated Rolling Deployments (3.1).
 */
class RolloutStore
{
    public const TABLE = 'semaphore_rollouts';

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
            Log::warning('Semaphore plugin: semaphore_rollouts table unavailable', ['exception' => get_class($e)]);

            return false;
        }
    }

    /** @param array<string,mixed> $record @return array<string,mixed> */
    public function create(array $record): array
    {
        if (! $this->ensureTable()) {
            throw new RuntimeException('Rollout table is unavailable.');
        }
        $now = now();
        $id = (int) DB::table(self::TABLE)->insertGetId([
            'project_id' => (int) $record['project_id'],
            'template_id' => (int) $record['template_id'],
            'template_name' => substr((string) ($record['template_name'] ?? ''), 0, 160),
            'rollback_template_id' => ! empty($record['rollback_template_id']) ? (int) $record['rollback_template_id'] : null,
            'name' => substr((string) $record['name'], 0, 160),
            'user_id' => (int) ($record['user_id'] ?? 0),
            'approval_id' => ! empty($record['approval_id']) ? (int) $record['approval_id'] : null,
            'change_ticket' => ! empty($record['change_ticket']) ? substr((string) $record['change_ticket'], 0, 64) : null,
            'plan_hash' => ! empty($record['plan_hash']) ? substr((string) $record['plan_hash'], 0, 64) : null,
            'username' => substr((string) ($record['username'] ?? ''), 0, 100),
            'confirmed_by' => ! empty($record['confirmed_by']) ? substr((string) $record['confirmed_by'], 0, 100) : null,
            'confirmed_at' => ! empty($record['confirmed_at']) ? (string) $record['confirmed_at'] : null,
            'status' => (string) ($record['status'] ?? 'planned'),
            'current_wave' => (int) ($record['current_wave'] ?? 0),
            'total_devices' => (int) ($record['total_devices'] ?? 0),
            'completed_devices' => (int) ($record['completed_devices'] ?? 0),
            'failed_devices' => (int) ($record['failed_devices'] ?? 0),
            'pause_reason' => $record['pause_reason'] ?? null,
            'config_json' => json_encode($record['config'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'waves_json' => json_encode($record['waves'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->find($id) ?? ($record + ['id' => $id]);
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

    /** @return list<array<string,mixed>> */
    public function recentForProject(?int $projectId = null, int $limit = 20): array
    {
        if (! $this->ensureTable()) {
            return [];
        }
        $q = DB::table(self::TABLE)->orderByDesc('id')->limit(max(1, min(100, $limit)));
        if ($projectId !== null && $projectId > 0) {
            $q->where('project_id', $projectId);
        }

        $out = [];
        foreach ($q->get() as $row) {
            $out[] = $this->hydrate($row);
        }

        return $out;
    }

    /**
     * Return all active non-terminal rollouts for the persistent background deployment controller (4.10).
     *
     * @return list<array<string,mixed>>
     */
    public function activeRollouts(int $limit = 50): array
    {
        if (! $this->ensureTable()) {
            return [];
        }
        $rows = DB::table(self::TABLE)
            ->whereIn('status', ['running', 'soaking', 'rollback_running'])
            ->orderBy('id')
            ->limit(max(1, min(200, $limit)))
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrate($row);
        }

        return $out;
    }

    /** @param array<string,mixed> $updates @return ?array<string,mixed> */
    public function update(int $id, array $updates): ?array
    {
        if ($id <= 0 || ! $this->ensureTable()) {
            return null;
        }
        $payload = ['updated_at' => now()];
        foreach (['status', 'current_wave', 'completed_devices', 'failed_devices', 'pause_reason'] as $k) {
            if (array_key_exists($k, $updates)) {
                $payload[$k] = $updates[$k];
            }
        }
        if (array_key_exists('waves', $updates)) {
            $payload['waves_json'] = json_encode($updates['waves'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('config', $updates)) {
            $payload['config_json'] = json_encode($updates['config'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $previousStatus = (string) (DB::table(self::TABLE)->where('id', $id)->value('status') ?? '');
        DB::table(self::TABLE)->where('id', $id)->update($payload);
        $updated = $this->find($id);
        $this->notifyStatusTransition($previousStatus, $updated);

        return $updated;
    }

    /**
     * Conditionally update a rollout only if it has NOT been paused or aborted concurrently (#14).
     *
     * @param array<string,mixed> $updates
     * @return ?array<string,mixed>
     */
    public function updateIfActive(int $id, array $updates): ?array
    {
        if ($id <= 0 || ! $this->ensureTable()) {
            return null;
        }

        return DB::transaction(function () use ($id, $updates): ?array {
            $row = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            if (in_array((string) ($row->status ?? ''), ['paused', 'aborted'], true)) {
                return $this->hydrate($row);
            }
            $payload = ['updated_at' => now()];
            foreach (['status', 'current_wave', 'completed_devices', 'failed_devices', 'pause_reason'] as $k) {
                if (array_key_exists($k, $updates)) {
                    $payload[$k] = $updates[$k];
                }
            }
            if (array_key_exists('waves', $updates)) {
                $payload['waves_json'] = json_encode($updates['waves'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            if (array_key_exists('config', $updates)) {
                $payload['config_json'] = json_encode($updates['config'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            $previousStatus = (string) ($row->status ?? '');
            DB::table(self::TABLE)->where('id', $id)->update($payload);
            $updated = $this->find($id);
            $this->notifyStatusTransition($previousStatus, $updated);

            return $updated;
        });
    }

    /**
     * Atomically claim a wave state transition (e.g. pending -> submitting) inside a
     * database row-locked transaction so concurrent advance/poll requests never launch
     * duplicate Semaphore tasks for the same rollout wave (2.6).
     *
     * @return ?array<string,mixed> Updated rollout if claim succeeded, or null if another request won
     */
    public function claimWaveTransition(int $id, int $waveIndex, string $fromStatus, string $toStatus): ?array
    {
        if ($id <= 0 || ! $this->ensureTable()) {
            return null;
        }

        return DB::transaction(function () use ($id, $waveIndex, $fromStatus, $toStatus): ?array {
            $row = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $hydrated = $this->hydrate($row);
            // Never overwrite an operator pause or abort when claiming a wave (#14).
            if (in_array((string) ($hydrated['status'] ?? ''), ['paused', 'aborted', 'completed'], true)) {
                return null;
            }
            $waves = $hydrated['waves'];
            if (! isset($waves[$waveIndex]) || ($waves[$waveIndex]['status'] ?? '') !== $fromStatus) {
                return null;
            }
            $waves[$waveIndex]['status'] = $toStatus;
            $waves[$waveIndex]['attempts'] = (int) ($waves[$waveIndex]['attempts'] ?? 0) + 1;

            DB::table(self::TABLE)->where('id', $id)->update([
                'status' => 'running',
                'current_wave' => $waveIndex,
                'waves_json' => json_encode($waves, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);

            $hydrated['status'] = 'running';
            $hydrated['current_wave'] = $waveIndex;
            $hydrated['waves'] = $waves;

            return $hydrated;
        });
    }

    public function delete(int $id): void
    {
        if ($id <= 0 || ! $this->ensureTable()) {
            return;
        }
        DB::table(self::TABLE)->where('id', $id)->delete();
    }

    /** @param ?array<string,mixed> $updated */
    private function notifyStatusTransition(string $previousStatus, ?array $updated): void
    {
        if ($updated === null) {
            return;
        }
        $newStatus = (string) ($updated['status'] ?? '');
        if ($newStatus === $previousStatus) {
            return;
        }
        $event = match ($newStatus) {
            'paused' => 'rollout_paused',
            'completed' => 'rollout_completed',
            default => '',
        };
        if ($event === '') {
            return;
        }
        $targets = [];
        if (is_array($updated['waves'] ?? null)) {
            foreach ($updated['waves'] as $w) {
                if (is_array($w['hostnames'] ?? null)) {
                    foreach ($w['hostnames'] as $hn) {
                        $targets[] = (string) $hn;
                    }
                }
            }
        }
        NotificationService::queueEvent($event, [
            'template' => (string) ($updated['name'] ?? ('Rollout #'.(int) ($updated['id'] ?? 0))),
            'targets' => $targets,
            'actor' => (string) ($updated['created_by'] ?? 'scheduler'),
            'status' => $newStatus,
            'url' => '/plugin/semaphore#rollouts',
            'detail' => $newStatus === 'paused'
                ? (string) ($updated['pause_reason'] ?? 'Rollout paused.')
                : 'All rollout waves completed.',
        ]);
    }

    /** @return array<string,mixed> */
    private function hydrate(object $row): array
    {
        $cfg = is_string($row->config_json ?? null) ? json_decode($row->config_json, true) : [];
        $waves = is_string($row->waves_json ?? null) ? json_decode($row->waves_json, true) : [];

        return [
            'id' => (int) ($row->id ?? 0),
            'project_id' => (int) ($row->project_id ?? 0),
            'template_id' => (int) ($row->template_id ?? 0),
            'template_name' => (string) ($row->template_name ?? ''),
            'rollback_template_id' => isset($row->rollback_template_id) ? (int) $row->rollback_template_id : null,
            'name' => (string) ($row->name ?? ''),
            'user_id' => (int) ($row->user_id ?? 0),
            'approval_id' => isset($row->approval_id) ? (int) $row->approval_id : null,
            'change_ticket' => isset($row->change_ticket) ? (string) $row->change_ticket : null,
            'plan_hash' => isset($row->plan_hash) ? (string) $row->plan_hash : null,
            'username' => (string) ($row->username ?? ''),
            'confirmed_by' => isset($row->confirmed_by) && trim((string) $row->confirmed_by) !== '' ? (string) $row->confirmed_by : null,
            'confirmed_at' => isset($row->confirmed_at) && trim((string) $row->confirmed_at) !== '' ? (string) $row->confirmed_at : null,
            'status' => (string) ($row->status ?? 'planned'),
            'current_wave' => (int) ($row->current_wave ?? 0),
            'total_devices' => (int) ($row->total_devices ?? 0),
            'completed_devices' => (int) ($row->completed_devices ?? 0),
            'failed_devices' => (int) ($row->failed_devices ?? 0),
            'pause_reason' => isset($row->pause_reason) ? (string) $row->pause_reason : null,
            'config' => is_array($cfg) ? $cfg : [],
            'waves' => is_array($waves) ? $waves : [],
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }
}
