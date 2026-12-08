<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Persistent mapping between Semaphore tasks, LibreNMS requesters, authorized
 * target device_ids, and Semaphore-created LibreNMS maintenance schedules.
 *
 * Used for per-task view/log/stop/delete authorization, maintenance window
 * ownership verification, and compensating cleanup tracking.
 */
class RunRecordStore
{
    public const TABLE = 'semaphore_runs';

    private static bool $tableChecked = false;

    public function ensureTable(): bool
    {
        if (self::$tableChecked) {
            return true;
        }
        try {
            if (! Schema::hasTable(self::TABLE)) {
                Schema::create(self::TABLE, static function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedInteger('project_id');
                    $table->unsignedBigInteger('task_id')->nullable();
                    $table->unsignedInteger('template_id')->default(0);
                    $table->unsignedBigInteger('user_id')->default(0);
                    $table->string('username', 100)->default('');
                    $table->json('device_ids');
                    $table->unsignedBigInteger('maintenance_schedule_id')->nullable();
                    $table->string('status', 32)->default('pending');
                    $table->timestamps();

                    $table->index(['project_id', 'task_id'], 'semaphore_runs_proj_task_idx');
                    $table->index('maintenance_schedule_id', 'semaphore_runs_maint_idx');
                    $table->index('user_id', 'semaphore_runs_user_idx');
                });
            }
            self::$tableChecked = true;

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: semaphore_runs table unavailable', ['exception' => get_class($e)]);

            return false;
        }
    }

    /**
     * Record a pending execution attempt (before calling Semaphore) so maintenance
     * schedule ownership and device scope are persisted even on ambiguous timeouts.
     *
     * @param list<int> $deviceIds
     */
    public function createPending(
        int $projectId,
        int $templateId,
        int $userId,
        string $username,
        array $deviceIds,
        ?int $maintenanceScheduleId = null,
    ): ?int {
        if (! $this->ensureTable()) {
            return null;
        }
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        $now = now();

        return (int) DB::table(self::TABLE)->insertGetId([
            'project_id' => $projectId,
            'task_id' => null,
            'template_id' => $templateId,
            'user_id' => $userId,
            'username' => substr($username, 0, 100),
            'device_ids' => json_encode($cleanIds),
            'maintenance_schedule_id' => $maintenanceScheduleId,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function markSubmitted(?int $recordId, int $taskId): void
    {
        if ($recordId === null || $recordId <= 0 || ! $this->ensureTable()) {
            return;
        }
        DB::table(self::TABLE)->where('id', $recordId)->update([
            'task_id' => $taskId,
            'status' => 'submitted',
            'updated_at' => now(),
        ]);
    }

    public function markFailedTrigger(?int $recordId, bool $maintenanceCleaned = false): void
    {
        if ($recordId === null || $recordId <= 0 || ! $this->ensureTable()) {
            return;
        }
        $update = ['status' => 'failed_trigger', 'updated_at' => now()];
        if ($maintenanceCleaned) {
            $update['maintenance_schedule_id'] = null;
        }
        DB::table(self::TABLE)->where('id', $recordId)->update($update);
    }

    public function markAmbiguousTimeout(?int $recordId): void
    {
        if ($recordId === null || $recordId <= 0 || ! $this->ensureTable()) {
            return;
        }
        DB::table(self::TABLE)->where('id', $recordId)->update([
            'status' => 'ambiguous_timeout',
            'updated_at' => now(),
        ]);
    }

    /** @return ?array{id:int,project_id:int,task_id:?int,template_id:int,user_id:int,username:string,device_ids:list<int>,maintenance_schedule_id:?int,status:string} */
    public function findByTask(int $projectId, int $taskId): ?array
    {
        if ($projectId <= 0 || $taskId <= 0 || ! $this->ensureTable()) {
            return null;
        }
        $row = DB::table(self::TABLE)
            ->where('project_id', $projectId)
            ->where('task_id', $taskId)
            ->orderByDesc('id')
            ->first();

        return $row !== null ? $this->hydrateRow($row) : null;
    }

    /**
     * Batch-load run records for a set of task IDs in a project (avoids N+1 queries in history).
     *
     * @param list<int> $taskIds
     * @return array<int,array{id:int,project_id:int,task_id:?int,template_id:int,user_id:int,username:string,device_ids:list<int>,maintenance_schedule_id:?int,status:string}>
     */
    public function findManyByTasks(int $projectId, array $taskIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $taskIds), static fn (int $id): bool => $id > 0)));
        if ($projectId <= 0 || $ids === [] || ! $this->ensureTable()) {
            return [];
        }
        $rows = DB::table(self::TABLE)
            ->where('project_id', $projectId)
            ->whereIn('task_id', $ids)
            ->orderBy('id')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $hydrated = $this->hydrateRow($row);
            if ($hydrated['task_id'] !== null) {
                $map[$hydrated['task_id']] = $hydrated;
            }
        }

        return $map;
    }

    /** @return ?array{id:int,project_id:int,task_id:?int,template_id:int,user_id:int,username:string,device_ids:list<int>,maintenance_schedule_id:?int,status:string} */
    public function findByMaintenanceSchedule(int $scheduleId): ?array
    {
        if ($scheduleId <= 0 || ! $this->ensureTable()) {
            return null;
        }
        $row = DB::table(self::TABLE)
            ->where('maintenance_schedule_id', $scheduleId)
            ->orderByDesc('id')
            ->first();

        return $row !== null ? $this->hydrateRow($row) : null;
    }

    /** @return array{id:int,project_id:int,task_id:?int,template_id:int,user_id:int,username:string,device_ids:list<int>,maintenance_schedule_id:?int,status:string} */
    private function hydrateRow(object $row): array
    {
        $decoded = is_string($row->device_ids ?? null) ? json_decode($row->device_ids, true) : [];
        $deviceIds = is_array($decoded)
            ? array_values(array_unique(array_filter(array_map('intval', $decoded), static fn (int $id): bool => $id > 0)))
            : [];

        return [
            'id' => (int) ($row->id ?? 0),
            'project_id' => (int) ($row->project_id ?? 0),
            'task_id' => isset($row->task_id) ? (int) $row->task_id : null,
            'template_id' => (int) ($row->template_id ?? 0),
            'user_id' => (int) ($row->user_id ?? 0),
            'username' => (string) ($row->username ?? ''),
            'device_ids' => $deviceIds,
            'maintenance_schedule_id' => isset($row->maintenance_schedule_id) ? (int) $row->maintenance_schedule_id : null,
            'status' => (string) ($row->status ?? ''),
        ];
    }
}
