<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use App\Models\AlertSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\MaintenanceBehavior;

/**
 * Integrates with native LibreNMS Scheduled Maintenance Windows (alert_schedule):
 * - Detects whether devices are currently in a LibreNMS maintenance window.
 * - Filters / enforces maintenance window exclusion policies on job triggers.
 * - Auto-schedules one-time LibreNMS maintenance windows for uncovered devices.
 * - Allows ending Semaphore-created maintenance windows early when a job completes.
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
     *
     * @param list<int> $deviceIds
     * @return ?int The created AlertSchedule schedule_id, or null if skipped/unavailable.
     */
    public function scheduleForDevices(array $deviceIds, int $minutes, string $templateName, string $username): ?int
    {
        $duration = SemaphorePolicy::validateMaintenanceMinutes($minutes);
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        if ($duration <= 0 || $ids === [] || ! class_exists(AlertSchedule::class)) {
            return null;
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

            return (int) $schedule->schedule_id;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: failed to create LibreNMS maintenance window', ['exception' => get_class($e)]);
            return null;
        }
    }

    /**
     * End a Semaphore-created LibreNMS maintenance window immediately so alerting resumes.
     * Refuses to modify maintenance windows that were not created by this plugin.
     */
    public function endScheduleNow(int $scheduleId): bool
    {
        if ($scheduleId <= 0 || ! class_exists(AlertSchedule::class)) {
            return false;
        }
        try {
            $schedule = AlertSchedule::query()->where('schedule_id', $scheduleId)->first();
            if ($schedule === null || ! str_starts_with((string) $schedule->title, self::TITLE_PREFIX)) {
                return false;
            }
            $schedule->end = Carbon::now();
            $schedule->save();

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: failed to end LibreNMS maintenance window', ['exception' => get_class($e)]);
            return false;
        }
    }
}
