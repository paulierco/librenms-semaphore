<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use App\Models\AlertSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\MaintenanceBehavior;
use RuntimeException;

/**
 * Integrates with native LibreNMS Scheduled Maintenance Windows (alert_schedule):
 * - Detects whether devices are currently in a LibreNMS maintenance window.
 * - Evaluates maintenance exclusion & requirement policies.
 * - Fails closed (throws RuntimeException) if creating a requested maintenance window fails.
 * - Provides compensating cleanup if Semaphore definitively rejects task submission.
 * - Verifies persistent RunRecord ownership & full device scope before ending a window early.
 */
final class MaintenanceService
{
    public const TITLE_PREFIX = 'Semaphore: ';

    /** Check whether a LibreNMS Device model is currently under an active maintenance window. */
    public function isDeviceInMaintenance(object $device): bool
    {
        try {
            if (method_exists($device, 'isUnderMaintenance')) {
                return (bool) $device->isUnderMaintenance();
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /**
     * Partition a list of target devices according to maintenance exclusion/requirement rules.
     *
     * @param list<array{device_id:int,target:string,in_maintenance:bool}> $candidates
     * @return array{
     *     eligible:list<array{device_id:int,target:string,in_maintenance:bool}>,
     *     excluded:list<string>,
     *     uncoveredIds:list<int>,
     *     blockedByRequire:bool
     * }
     */
    public static function evaluateTargets(
        array $candidates,
        bool $excludeInMaintenance,
        bool $requireMaintenance,
        int $autoMaintMinutes,
        bool $isDisruptive,
        bool $dryRun,
    ): array {
        $eligible = [];
        $excluded = [];
        $uncoveredIds = [];

        foreach ($candidates as $c) {
            if ($excludeInMaintenance && $c['in_maintenance']) {
                $excluded[] = $c['target'];
                continue;
            }
            $eligible[] = $c;
            if (! $c['in_maintenance']) {
                $uncoveredIds[] = $c['device_id'];
            }
        }

        $blockedByRequire = $requireMaintenance
            && $isDisruptive
            && ! $dryRun
            && $autoMaintMinutes <= 0
            && $uncoveredIds !== [];

        return [
            'eligible' => $eligible,
            'excluded' => $excluded,
            'uncoveredIds' => array_values(array_unique($uncoveredIds)),
            'blockedByRequire' => $blockedByRequire,
        ];
    }

    /**
     * Create a one-time LibreNMS maintenance window covering $deviceIds for $minutes.
     * Fails closed by throwing RuntimeException if creation fails so callers abort execution.
     *
     * @param list<int> $deviceIds
     * @return ?int The created AlertSchedule schedule_id, or null only when no duration/devices were requested.
     */
    public function scheduleForDevices(array $deviceIds, int $minutes, string $templateName, string $username): ?int
    {
        $duration = SemaphorePolicy::validateMaintenanceMinutes($minutes);
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        if ($duration <= 0 || $ids === []) {
            return null;
        }
        if (! class_exists(AlertSchedule::class)) {
            throw new RuntimeException('LibreNMS AlertSchedule model is unavailable; cannot create maintenance window.');
        }

        try {
            $behavior = class_exists(MaintenanceBehavior::class)
                ? MaintenanceBehavior::fromConfig()
                : 1;
            $title = substr(self::TITLE_PREFIX.trim($templateName), 0, 255);
            $notes = substr("Auto-scheduled by {$username} via librenms-semaphore ({$duration}m)", 0, 255);

            $schedule = new AlertSchedule([
                'title' => $title,
                'notes' => $notes,
                'recurring' => 0,
                'behavior' => $behavior,
            ]);
            $schedule->start = Carbon::now();
            $schedule->end = Carbon::now()->addMinutes($duration);
            $schedule->recurring_day = null;

            DB::transaction(static function () use ($schedule, $ids): void {
                $schedule->save();
                $schedule->devices()->sync($ids);
            });

            $scheduleId = (int) $schedule->schedule_id;
            if ($scheduleId <= 0) {
                throw new RuntimeException('LibreNMS did not return a valid maintenance schedule ID.');
            }

            return $scheduleId;
        } catch (\Throwable $e) {
            Log::error('Semaphore plugin: failed to create LibreNMS maintenance window', ['exception' => get_class($e)]);
            throw new RuntimeException('Failed to create LibreNMS maintenance window: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * Compensating cleanup for a maintenance window we just created when Semaphore
     * definitively rejected the task submission (no job was started).
     */
    public function cancelCreatedSchedule(?int $scheduleId): bool
    {
        if ($scheduleId === null || $scheduleId <= 0 || ! class_exists(AlertSchedule::class)) {
            return false;
        }
        try {
            $schedule = AlertSchedule::query()->where('schedule_id', $scheduleId)->first();
            if ($schedule === null) {
                return false;
            }
            DB::transaction(static function () use ($schedule): void {
                $schedule->devices()->detach();
                $schedule->delete();
            });

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: compensating maintenance cleanup failed', ['schedule_id' => $scheduleId, 'exception' => get_class($e)]);

            return false;
        }
    }

    /**
     * End a Semaphore-created LibreNMS maintenance window immediately after verifying
     * persistent RunRecord ownership and per-device `update` authorization.
     *
     * @return array{ok:bool,status:int,message:string}
     */
    public function endScheduleAuthorized(int $scheduleId, object $user, RunRecordStore $runs, TaskAuthorizationService $auth): array
    {
        if ($scheduleId <= 0 || ! class_exists(AlertSchedule::class)) {
            return ['ok' => false, 'status' => 422, 'message' => 'Invalid maintenance schedule ID.'];
        }

        $record = $runs->findByMaintenanceSchedule($scheduleId);
        if ($record === null) {
            return ['ok' => false, 'status' => 403, 'message' => 'Maintenance window is not linked to a Semaphore plugin run record.'];
        }

        $schedule = AlertSchedule::query()->where('schedule_id', $scheduleId)->first();
        if ($schedule === null) {
            return ['ok' => false, 'status' => 404, 'message' => 'Maintenance window no longer exists.'];
        }

        $scheduleDeviceIds = $schedule->devices()->pluck('devices.device_id')->map(static fn ($id): int => (int) $id)->all();
        $allowed = TaskAuthorizationService::evaluateMaintenanceEnd(
            $auth->isGlobalAdmin($user),
            (int) ($user->user_id ?? 0),
            $record,
            $scheduleDeviceIds,
            (bool) config('semaphore.allow_team_task_control', false),
            static fn (int $deviceId): bool => $auth->userAllowsAllDeviceIds($user, [$deviceId], 'update')
        );

        if (! $allowed) {
            return ['ok' => false, 'status' => 403, 'message' => 'You are not authorized to end this maintenance window.'];
        }

        try {
            $schedule->end = Carbon::now();
            $schedule->save();

            return ['ok' => true, 'status' => 200, 'message' => "LibreNMS maintenance window #{$scheduleId} ended — alerting resumed."];
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: failed to end LibreNMS maintenance window', ['exception' => get_class($e)]);

            return ['ok' => false, 'status' => 500, 'message' => 'Failed to end LibreNMS maintenance window.'];
        }
    }
}
