<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Per-device short-lived execution lock preventing two concurrent automation
 * submissions from racing on the same network device.
 *
 * Uses Laravel Cache atomic `add()` when available, with an in-process fallback
 * for standalone unit tests.
 */
class DeviceLockService
{
    /** @var array<int,array{owner:string,expires:int}> */
    private array $memoryLocks = [];

    /**
     * Attempt to acquire exclusive locks for all target device IDs.
     * If any device is already locked, releases any partial locks acquired and returns the busy IDs.
     *
     * @param list<int> $deviceIds
     * @return array{acquired:bool,busyDeviceIds:list<int>}
     */
    public function acquire(array $deviceIds, string $owner, int $ttlSeconds = 60): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['acquired' => true, 'busyDeviceIds' => []];
        }

        $ttl = max(5, min(600, $ttlSeconds));
        $acquired = [];
        $busy = [];

        foreach ($ids as $id) {
            if ($this->lockOne($id, $owner, $ttl)) {
                $acquired[] = $id;
            } else {
                $busy[] = $id;
            }
        }

        if ($busy !== []) {
            $this->release($acquired, $owner);

            return ['acquired' => false, 'busyDeviceIds' => $busy];
        }

        return ['acquired' => true, 'busyDeviceIds' => []];
    }

    /** @param list<int> $deviceIds */
    public function release(array $deviceIds, string $owner): void
    {
        foreach ($deviceIds as $id) {
            $did = (int) $id;
            if ($did <= 0) {
                continue;
            }
            if (class_exists(Cache::class)) {
                $key = $this->cacheKey($did);
                try {
                    if (Cache::get($key) === $owner) {
                        Cache::forget($key);
                    }
                } catch (\Throwable) {
                }
            } else {
                if (isset($this->memoryLocks[$did]) && $this->memoryLocks[$did]['owner'] === $owner) {
                    unset($this->memoryLocks[$did]);
                }
            }
        }
    }

    private function lockOne(int $deviceId, string $owner, int $ttl): bool
    {
        if (class_exists(Cache::class)) {
            try {
                return (bool) Cache::add($this->cacheKey($deviceId), $owner, $ttl);
            } catch (\Throwable) {
                return true;
            }
        }

        $now = time();
        if (isset($this->memoryLocks[$deviceId]) && $this->memoryLocks[$deviceId]['expires'] > $now) {
            return false;
        }
        $this->memoryLocks[$deviceId] = ['owner' => $owner, 'expires' => $now + $ttl];

        return true;
    }

    private function cacheKey(int $deviceId): string
    {
        return "librenms-semaphore-dev-lock:{$deviceId}";
    }
}
