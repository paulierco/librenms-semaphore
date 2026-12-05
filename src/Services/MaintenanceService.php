<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use App\Models\AlertSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\MaintenanceBehavior;

/**
 * Schedules native LibreNMS Maintenance Windows (alert_schedule) when triggering
 * switch upgrades or disruptive playbooks so LibreNMS does not emit false alerts.
 */
final class MaintenanceService
{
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
            $title = substr('Semaphore: '.trim($templateName), 0, 255);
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
}
