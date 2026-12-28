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
    public const STATE_ACTIVE = 'active';
    public const STATE_INACTIVE = 'inactive';
    public const STATE_UNKNOWN = 'unknown';

    /**
     * Three-state LibreNMS maintenance status (`active`, `inactive`, `unknown`).
     * Never silently collapses lookup failures into `inactive`.
     */
    public function deviceMaintenanceState(object $device): string
    {
        try {
            if (! method_exists($device, 'isUnderMaintenance')) {
                return self::STATE_UNKNOWN;
            }

            return $device->isUnderMaintenance() ? self::STATE_ACTIVE : self::STATE_INACTIVE;
        } catch (\Throwable $e) {
            try {
                if (class_exists(Log::class)) {
                    Log::warning('Semaphore plugin: failed to determine LibreNMS maintenance state', [
                        'device_id' => $device->device_id ?? null,
                        'exception' => get_class($e),
                    ]);
                }
            } catch (\Throwable) {
                // Ignore in CLI unit tests.
            }

            return self::STATE_UNKNOWN;
        }
    }

    /** Convenience boolean for UI badges (true only when definitively active). */
    public function isDeviceInMaintenance(object $device): bool
    {
        return $this->deviceMaintenanceState($device) === self::STATE_ACTIVE;
    }

    /**
     * Partition a list of target devices according to three-state maintenance rules.
     *
     * @param list<array{device_id:int,target:string,maintenance_state?:string,in_maintenance?:bool}> $candidates
     * @return array{
     *     eligible:list<array{device_id:int,target:string,maintenance_state:string,in_maintenance:bool}>,
     *     excluded:list<string>,
     *     uncoveredIds:list<int>,
     *     unknownTargets:list<string>,
     *     blockedByUnknown:bool,
     *     blockedByRequire:bool
     * }
     */
    public static function evaluateTargets(
        array $candidates,
        bool $excludeInMaintenance,
        bool $requireMaintenance,
        int $autoMaintMinutes,
        bool $isDisruptive,
        bool $dryRunBypassAllowed,
    ): array {
        $eligible = [];
        $excluded = [];
        $uncoveredIds = [];
        $unknownTargets = [];

        foreach ($candidates as $c) {
            $state = $c['maintenance_state']
                ?? (! empty($c['in_maintenance']) ? self::STATE_ACTIVE : self::STATE_INACTIVE);

            if ($state === self::STATE_UNKNOWN) {
                $unknownTargets[] = $c['target'];
                $eligible[] = array_merge($c, [
                    'device_id' => $c['device_id'],
                    'target' => $c['target'],
                    'maintenance_state' => self::STATE_UNKNOWN,
                    'in_maintenance' => false,
                ]);
                $uncoveredIds[] = $c['device_id'];
                continue;
            }

            if ($excludeInMaintenance && $state === self::STATE_ACTIVE) {
                $excluded[] = $c['target'];
                continue;
            }

            $eligible[] = array_merge($c, [
                'device_id' => $c['device_id'],
                'target' => $c['target'],
                'maintenance_state' => $state,
                'in_maintenance' => $state === self::STATE_ACTIVE,
            ]);
            if ($state !== self::STATE_ACTIVE) {
                $uncoveredIds[] = $c['device_id'];
            }
        }

        // Fail closed when maintenance state cannot be determined on any target for
        // disruptive operations, or when exclusion/requirement policies are active.
        $blockedByUnknown = $unknownTargets !== []
            && ! $dryRunBypassAllowed
            && ($isDisruptive || $excludeInMaintenance || $requireMaintenance);

        $blockedByRequire = $requireMaintenance
            && $isDisruptive
            && ! $dryRunBypassAllowed
            && $autoMaintMinutes <= 0
            && $uncoveredIds !== [];

        return [
            'eligible' => $eligible,
            'excluded' => $excluded,
            'uncoveredIds' => array_values(array_unique($uncoveredIds)),
            'unknownTargets' => $unknownTargets,
            'blockedByUnknown' => $blockedByUnknown,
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
