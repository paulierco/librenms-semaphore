<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only aggregator building a vertical automation timeline for a single device (Finding B4).
 * Reads exclusively from existing plugin tables (no new writes, no new migrations).
 */
class DeviceTimelineService
{
    public const VALID_TYPES = ['run', 'approval', 'rollout', 'maintenance', 'lock', 'firmware'];

    /**
     * @return list<array{type:string,title:string,detail:string,status:string,timestamp:string,actor:string,meta:array<string,mixed>}>
     */
    public function forDevice(int $deviceId, ?string $typeFilter = null, int $limit = 60): array
    {
        if ($deviceId <= 0) {
            return [];
        }
        $filter = $typeFilter !== null ? strtolower(trim($typeFilter)) : '';
        if ($filter === 'all') {
            $filter = '';
        }
        $events = [];

        // 1. Runs (and embedded maintenance windows + change impact validation)
        if (Schema::hasTable(RunRecordStore::TABLE)) {
            $rows = DB::table(RunRecordStore::TABLE)
                ->orderByDesc('id')
                ->limit(250)
                ->get(['id', 'task_id', 'template_id', 'username', 'device_ids', 'status', 'validation_state', 'maintenance_schedule_id', 'created_at', 'finished_at']);
            foreach ($rows as $row) {
                $ids = is_string($row->device_ids ?? null) ? (json_decode($row->device_ids, true) ?: []) : [];
                if (! is_array($ids) || ! in_array($deviceId, array_map('intval', $ids), true)) {
                    continue;
                }
                $taskId = isset($row->task_id) ? (int) $row->task_id : 0;
                $valState = (string) ($row->validation_state ?? 'not_run');
                $status = (string) ($row->status ?? '');
                $ts = (string) ($row->finished_at ?? $row->created_at ?? '');

                $events[] = [
                    'type' => 'run',
                    'title' => $taskId > 0 ? "Task #{$taskId}" : "Run #".(int) $row->id,
                    'detail' => "Template #".(int) $row->template_id.($valState !== '' && $valState !== 'not_run' ? " · impact: {$valState}" : ''),
                    'status' => $status,
                    'timestamp' => $ts,
                    'actor' => (string) ($row->username ?? ''),
                    'meta' => [
                        'task_id' => $taskId,
                        'template_id' => (int) $row->template_id,
                        'validation_state' => $valState,
                    ],
                ];

                if (! empty($row->maintenance_schedule_id)) {
                    $events[] = [
                        'type' => 'maintenance',
                        'title' => 'Maintenance window #'.(int) $row->maintenance_schedule_id,
                        'detail' => $taskId > 0 ? "Scheduled for task #{$taskId}" : 'Scheduled for automation run',
                        'status' => 'scheduled',
                        'timestamp' => (string) ($row->created_at ?? ''),
                        'actor' => (string) ($row->username ?? ''),
                        'meta' => ['schedule_id' => (int) $row->maintenance_schedule_id],
                    ];
                }
            }
        }

        // 2. Change approvals targeting this device
        if (Schema::hasTable(ChangeApprovalService::TABLE)) {
            $rows = DB::table(ChangeApprovalService::TABLE)
                ->orderByDesc('id')
                ->limit(150)
                ->get(['id', 'template_name', 'risk_level', 'status', 'requester_username', 'change_ticket', 'payload_json', 'created_at', 'updated_at']);
            foreach ($rows as $row) {
                $payload = is_string($row->payload_json ?? null) ? (json_decode($row->payload_json, true) ?: []) : [];
                $ids = is_array($payload['device_ids'] ?? null) ? array_map('intval', $payload['device_ids']) : [];
                if (! in_array($deviceId, $ids, true)) {
                    continue;
                }
                $ticket = isset($row->change_ticket) && (string) $row->change_ticket !== '' ? " · {$row->change_ticket}" : '';
                $events[] = [
                    'type' => 'approval',
                    'title' => 'Approval #'.(int) $row->id.': '.(string) ($row->template_name ?? ''),
                    'detail' => strtoupper((string) ($row->risk_level ?? '')).$ticket,
                    'status' => (string) ($row->status ?? ''),
                    'timestamp' => (string) ($row->updated_at ?? $row->created_at ?? ''),
                    'actor' => (string) ($row->requester_username ?? ''),
                    'meta' => ['approval_id' => (int) $row->id],
                ];
            }
        }

        // 3. Rolling deployment waves containing this device
        if (Schema::hasTable(RolloutStore::TABLE)) {
            $rows = DB::table(RolloutStore::TABLE)
                ->orderByDesc('id')
                ->limit(80)
                ->get(['id', 'name', 'status', 'username', 'waves_json', 'created_at', 'updated_at']);
            foreach ($rows as $row) {
                $waves = is_string($row->waves_json ?? null) ? (json_decode($row->waves_json, true) ?: []) : [];
                if (! is_array($waves)) {
                    continue;
                }
                foreach ($waves as $idx => $w) {
                    $ids = is_array($w['device_ids'] ?? null) ? array_map('intval', $w['device_ids']) : [];
                    if (! in_array($deviceId, $ids, true)) {
                        continue;
                    }
                    $events[] = [
                        'type' => 'rollout',
                        'title' => 'Rollout #'.(int) $row->id.': '.(string) ($row->name ?? ''),
                        'detail' => 'Wave '.($idx + 1).' ('.(string) ($w['status'] ?? 'pending').')',
                        'status' => (string) ($w['status'] ?? $row->status ?? ''),
                        'timestamp' => (string) ($w['finished_at'] ?? $w['started_at'] ?? $row->updated_at ?? $row->created_at ?? ''),
                        'actor' => (string) ($row->username ?? ''),
                        'meta' => ['rollout_id' => (int) $row->id, 'wave_index' => $idx],
                    ];
                }
            }
        }

        // 4. Active device lock
        if (Schema::hasTable(DeviceLockService::TABLE)) {
            $lock = DB::table(DeviceLockService::TABLE)
                ->where('device_id', $deviceId)
                ->where('expires_at', '>', time())
                ->first(['owner', 'expires_at']);
            if ($lock !== null) {
                $events[] = [
                    'type' => 'lock',
                    'title' => 'Active execution lock',
                    'detail' => 'Owner: '.(string) ($lock->owner ?? '').' · expires '.gmdate('Y-m-d H:i:s', (int) ($lock->expires_at ?? 0)).' UTC',
                    'status' => 'locked',
                    'timestamp' => gmdate('Y-m-d H:i:s'),
                    'actor' => (string) ($lock->owner ?? ''),
                    'meta' => ['expires_at' => (int) ($lock->expires_at ?? 0)],
                ];
            }
        }

        if ($filter !== '' && in_array($filter, self::VALID_TYPES, true)) {
            $events = array_values(array_filter($events, static fn (array $e): bool => $e['type'] === $filter));
        }

        usort($events, static fn (array $a, array $b): int => strcmp($b['timestamp'], $a['timestamp']));

        return array_slice($events, 0, max(1, min(200, $limit)));
    }
}
