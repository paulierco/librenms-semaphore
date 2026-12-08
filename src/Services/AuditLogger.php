<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use App\Models\Device;
use App\Models\Eventlog;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\Severity;

/**
 * Audit trail for Semaphore automation actions in LibreNMS Eventlog and Laravel logs.
 */
final class AuditLogger
{
    public static function recordTrigger(
        string $username,
        string $templateName,
        int $taskId,
        bool $dryRun,
        ?Device $device = null,
        ?string $groupName = null,
        int $hostCount = 1,
    ): void {
        $mode = $dryRun ? ' (dry-run)' : '';
        $scope = $groupName !== null
            ? "group '{$groupName}' ({$hostCount} hosts)"
            : ($device !== null ? (string) $device->hostname : "{$hostCount} host(s)");
        $text = "Semaphore task #{$taskId} triggered by {$username}: {$templateName}{$mode} on {$scope}";

        self::write($text, $device, $taskId);
    }

    public static function recordStop(string $username, int $taskId): void
    {
        $text = "Semaphore task #{$taskId} stop requested by {$username}";
        self::write($text, null, $taskId);
    }

    public static function recordScheduleToggle(string $username, int $scheduleId, bool $active): void
    {
        $state = $active ? 'resumed' : 'paused';
        $text = "Semaphore schedule #{$scheduleId} {$state} by {$username}";
        self::write($text, null, $scheduleId);
    }

    public static function recordScheduleCreate(string $username, int $scheduleId, string $name, string $cron): void
    {
        $text = "Semaphore schedule #{$scheduleId} '{$name}' ({$cron}) created by {$username}";
        self::write($text, null, $scheduleId);
    }

    public static function recordScheduleDelete(string $username, int $scheduleId): void
    {
        $text = "Semaphore schedule #{$scheduleId} deleted by {$username}";
        self::write($text, null, $scheduleId);
    }

    public static function recordRediscover(string $username, Device $device): void
    {
        $text = "Semaphore: LibreNMS rediscovery scheduled for {$device->hostname} by {$username}";
        self::write($text, $device, (int) $device->device_id);
    }

    public static function recordResourceChange(string $username, string $action, string $resourceType, int $resourceId, string $label = ''): void
    {
        $suffix = $label !== '' ? " '{$label}'" : '';
        $text = "Semaphore {$resourceType} #{$resourceId}{$suffix} {$action} by {$username}";
        self::write($text, null, $resourceId);
    }

    public static function recordMaintenanceFailure(string $username, string $templateName, string $reason, ?Device $device = null): void
    {
        $text = "Semaphore aborted '{$templateName}' by {$username}: maintenance window creation failed ({$reason})";
        self::write($text, $device, 0);
    }

    public static function recordMaintenanceCleanup(string $username, int $scheduleId, string $reason): void
    {
        $text = "Semaphore cleaned up maintenance window #{$scheduleId} for {$username}: {$reason}";
        self::write($text, null, $scheduleId);
    }

    private static function write(string $message, ?Device $device, int $taskId): void
    {
        try {
            if (class_exists(Eventlog::class) && class_exists(Severity::class)) {
                Eventlog::log($message, $device, 'semaphore', Severity::Info, $taskId);
            }
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: failed to write LibreNMS Eventlog', ['exception' => get_class($e)]);
        }
        Log::info($message, ['semaphore_task_id' => $taskId]);
    }
}
