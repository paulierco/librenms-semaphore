<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use App\Models\Device;
use Illuminate\Support\Facades\Gate;

/**
 * Enforces per-task device-scoped authorization for viewing logs/history,
 * stopping/deleting tasks, and ending Semaphore-created maintenance windows.
 */
final class TaskAuthorizationService
{
    public function __construct(
        private readonly RunRecordStore $runs,
    ) {
    }

    /**
     * Filter a list of Semaphore tasks down to those $user is authorized to view.
     *
     * @param list<array<string,mixed>> $tasks
     * @return list<array<string,mixed>>
     */
    public function filterVisibleTasks(object $user, int $projectId, array $tasks): array
    {
        if ($this->isGlobalAdmin($user) || $this->hasGlobalRead($user)) {
            return $tasks;
        }

        $taskIds = array_values(array_filter(array_map(static fn (array $t): int => (int) ($t['id'] ?? 0), $tasks)));
        $records = $this->runs->findManyByTasks($projectId, $taskIds);

        $visible = [];
        foreach ($tasks as $task) {
            $tid = (int) ($task['id'] ?? 0);
            $record = $records[$tid] ?? null;
            if ($this->canViewTask($user, $task, $record)) {
                $visible[] = $task;
            }
        }

        return $visible;
    }

    /**
     * Check whether $user may view a specific Semaphore task's metadata & console logs.
     *
     * @param array<string,mixed> $task
     * @param ?array{user_id:int,device_ids:list<int>} $record
     */
    public function canViewTask(object $user, array $task, ?array $record = null): bool
    {
        if ($this->isGlobalAdmin($user) || $this->hasGlobalRead($user)) {
            return true;
        }

        $proj = (int) ($task['project_id'] ?? 0);
        $tid = (int) ($task['id'] ?? 0);
        if ($record === null && $proj > 0 && $tid > 0) {
            $record = $this->runs->findByTask($proj, $tid);
        }

        if ($record !== null && $record['device_ids'] !== []) {
            return $this->userAllowsAllDeviceIds($user, $record['device_ids'], 'view');
        }

        // External task (started directly in Semaphore UI outside LibreNMS):
        // only allow scoped users if every host token in `limit` resolves to an authorized LibreNMS device.
        return $this->userAllowsLimitTokens($user, (string) ($task['limit'] ?? ''), 'view');
    }

    /**
     * Check whether $user may stop or delete a specific Semaphore task.
     *
     * Rules:
     * - LibreNMS global admin (`plugin.admin`): always allowed.
     * - Original requester (`record.user_id === user.user_id`): allowed if user still has `update` on all target devices.
     * - Team / same-scope engineer (different user): allowed ONLY when `semaphore.allow_team_task_control` is true
     *   AND user has `update` permission on EVERY target device.
     *
     * @param array<string,mixed> $task
     * @param ?array{user_id:int,device_ids:list<int>} $record
     */
    public function canManageTask(object $user, array $task, ?array $record = null): bool
    {
        if ($this->isGlobalAdmin($user)) {
            return true;
        }

        $proj = (int) ($task['project_id'] ?? 0);
        $tid = (int) ($task['id'] ?? 0);
        if ($record === null && $proj > 0 && $tid > 0) {
            $record = $this->runs->findByTask($proj, $tid);
        }

        $allowTeam = (bool) config('semaphore.allow_team_task_control', false);
        $uid = (int) ($user->user_id ?? 0);

        if ($record !== null && $record['device_ids'] !== []) {
            $isOwner = $uid > 0 && $record['user_id'] === $uid;
            if (! $isOwner && ! $allowTeam) {
                return false;
            }

            return $this->userAllowsAllDeviceIds($user, $record['device_ids'], 'update');
        }

        // External task not recorded in LibreNMS: only allow non-admin if team control is enabled
        // AND every host in `limit` resolves to a device the user can update.
        if (! $allowTeam) {
            return false;
        }

        return $this->userAllowsLimitTokens($user, (string) ($task['limit'] ?? ''), 'update');
    }

    /**
     * Pure authorization evaluator for ending a maintenance schedule (unit-testable).
     *
     * @param ?array{user_id:int,device_ids:list<int>} $record
     * @param list<int> $scheduleDeviceIds Actual device IDs attached to the AlertSchedule in DB
     * @param callable(int):bool $canUpdateDevice
     */
    public static function evaluateMaintenanceEnd(
        bool $isGlobalAdmin,
        int $currentUserId,
        ?array $record,
        array $scheduleDeviceIds,
        bool $allowTeamControl,
        callable $canUpdateDevice,
    ): bool {
        if ($record === null) {
            return false;
        }
        if ($isGlobalAdmin) {
            return true;
        }

        $isOwner = $currentUserId > 0 && $record['user_id'] === $currentUserId;
        if (! $isOwner && ! $allowTeamControl) {
            return false;
        }

        $allIds = array_values(array_unique(array_merge($record['device_ids'], $scheduleDeviceIds)));
        if ($allIds === []) {
            return false;
        }
        foreach ($allIds as $id) {
            if (! $canUpdateDevice((int) $id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Pure authorization evaluator for stopping/deleting a task (unit-testable).
     *
     * @param ?array{user_id:int,device_ids:list<int>} $record
     * @param callable(int):bool $canUpdateDevice
     */
    public static function evaluateTaskManage(
        bool $isGlobalAdmin,
        int $currentUserId,
        ?array $record,
        bool $allowTeamControl,
        callable $canUpdateDevice,
    ): bool {
        if ($isGlobalAdmin) {
            return true;
        }
        if ($record === null || $record['device_ids'] === []) {
            return false;
        }
        $isOwner = $currentUserId > 0 && $record['user_id'] === $currentUserId;
        if (! $isOwner && ! $allowTeamControl) {
            return false;
        }
        foreach ($record['device_ids'] as $id) {
            if (! $canUpdateDevice((int) $id)) {
                return false;
            }
        }

        return true;
    }

    public function isGlobalAdmin(object $user): bool
    {
        try {
            return Gate::forUser($user)->allows('plugin.admin');
        } catch (\Throwable) {
            return false;
        }
    }

    public function hasGlobalRead(object $user): bool
    {
        try {
            return Gate::forUser($user)->allows('viewAll', Device::class)
                || (method_exists($user, 'can') && (bool) $user->can('global-read'));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Check whether $user may view a record targeting $deviceIds (plans, rollouts, approvals, reports).
     * Admins and global-read users may view all; scoped users must have `view` on every device ID.
     *
     * @param list<int> $deviceIds
     */
    public function canViewDeviceIds(object $user, array $deviceIds, int $ownerUserId = 0): bool
    {
        if ($this->isGlobalAdmin($user) || $this->hasGlobalRead($user)) {
            return true;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            $uid = (int) ($user->user_id ?? 0);

            return $uid > 0 && $ownerUserId > 0 && $uid === $ownerUserId;
        }

        return $this->userAllowsAllDeviceIds($user, $ids, 'view');
    }

    /**
     * Resolve the set of device IDs visible to $user in one batched query (avoids N+1
     * permission checks across list endpoints — Finding A6).
     *
     * Returns `null` for global admins and global-read users (meaning all devices are visible),
     * or an associative map `[device_id => true]` for scoped users.
     *
     * @param list<int> $candidateDeviceIds
     * @return ?array<int,true>
     */
    public function visibleDeviceIdMap(object $user, array $candidateDeviceIds): ?array
    {
        if ($this->isGlobalAdmin($user) || $this->hasGlobalRead($user)) {
            return null;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $candidateDeviceIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $visible = [];
        foreach (Device::query()->whereIn('device_id', $ids)->get() as $dev) {
            if (Gate::forUser($user)->allows('view', $dev)) {
                $visible[(int) $dev->device_id] = true;
            }
        }

        return $visible;
    }

    /**
     * Check record visibility against a pre-resolved `visibleDeviceIdMap()`.
     *
     * @param ?array<int,true> $visibleMap Null means global admin / global read
     * @param list<int> $deviceIds
     */
    public static function canViewFromVisibleMap(object $user, ?array $visibleMap, array $deviceIds, int $ownerUserId = 0): bool
    {
        if ($visibleMap === null) {
            return true;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            $uid = (int) ($user->user_id ?? 0);

            return $uid > 0 && $ownerUserId > 0 && $uid === $ownerUserId;
        }
        foreach ($ids as $id) {
            if (! isset($visibleMap[$id])) {
                return false;
            }
        }

        return true;
    }

    /** @param list<int> $deviceIds */
    public function userAllowsAllDeviceIds(object $user, array $deviceIds, string $ability): bool
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return false;
        }
        $devices = Device::query()->whereIn('device_id', $ids)->get();
        if ($devices->count() !== count($ids)) {
            return false;
        }
        foreach ($devices as $dev) {
            if (! Gate::forUser($user)->allows($ability, $dev)) {
                return false;
            }
        }

        return true;
    }

    private function userAllowsLimitTokens(object $user, string $limit, string $ability): bool
    {
        $raw = trim($limit);
        if ($raw === '' || strtolower($raw) === 'all') {
            return false;
        }
        $tokens = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), static fn (string $t): bool => $t !== '')));
        if ($tokens === []) {
            return false;
        }
        $useIp = strtolower((string) config('semaphore.target_field', 'hostname')) === 'ip';
        if ($useIp) {
            $packedMap = [];
            foreach ($tokens as $tok) {
                $bin = @inet_pton($tok);
                if ($bin !== false) {
                    $packedMap[$tok] = $bin;
                }
            }
            if (count($packedMap) !== count($tokens)) {
                return false;
            }
            $devices = Device::query()->whereIn('ip', array_values($packedMap))->get();
            $byKey = [];
            foreach ($devices as $dev) {
                $rawIp = method_exists($dev, 'getRawOriginal') ? (string) $dev->getRawOriginal('ip') : '';
                if ($rawIp !== '') {
                    $byKey[$rawIp] = $dev;
                } elseif (! empty($dev->ip)) {
                    $bin = @inet_pton((string) $dev->ip);
                    if ($bin !== false) {
                        $byKey[$bin] = $dev;
                    }
                }
            }
            foreach ($tokens as $tok) {
                $dev = $byKey[$packedMap[$tok]] ?? null;
                if ($dev === null || ! Gate::forUser($user)->allows($ability, $dev)) {
                    return false;
                }
            }

            return true;
        }

        $devices = Device::query()->whereIn('hostname', $tokens)->get();
        $byKey = [];
        foreach ($devices as $dev) {
            if (! empty($dev->hostname)) {
                $byKey[strtolower((string) $dev->hostname)] = $dev;
            }
        }
        foreach ($tokens as $tok) {
            $dev = $byKey[strtolower($tok)] ?? null;
            if ($dev === null || ! Gate::forUser($user)->allows($ability, $dev)) {
                return false;
            }
        }

        return true;
    }
}
