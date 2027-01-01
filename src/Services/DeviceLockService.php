<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Plugins\Semaphore\Exceptions\DeviceLockUnavailableException;

/**
 * Per-device short-lived execution lock preventing two concurrent automation
 * submissions from racing on the same network device.
 *
 * Fail-closed design (2.1):
 *   1. Uses shared Laravel Cache (`Cache::add`, e.g. Redis) when available.
 *   2. Falls back to the shared `semaphore_device_locks` database table if Cache throws.
 *   3. NEVER fails open — throws DeviceLockUnavailableException (HTTP 503) if no
 *      shared locking backend is available in a Laravel runtime.
 *   4. Uses an in-process map ONLY when running standalone unit tests without Laravel.
 */
class DeviceLockService
{
    public const TABLE = 'semaphore_device_locks';

    /** @var array<int,array{owner:string,expires:int}> */
    private array $memoryLocks = [];

    private static bool $tableChecked = false;

    /** @var ?callable(int,string,int):bool Optional lock backend override for unit tests */
    private $customLockBackend;

    /** @var ?callable(int,string):void Optional unlock backend override for unit tests */
    private $customUnlockBackend;

    /**
     * @param ?callable(int,string,int):bool $customLockBackend
     * @param ?callable(int,string):void $customUnlockBackend
     */
    public function __construct(?callable $customLockBackend = null, ?callable $customUnlockBackend = null)
    {
        $this->customLockBackend = $customLockBackend;
        $this->customUnlockBackend = $customUnlockBackend;
    }

    /**
     * Attempt to acquire exclusive locks for all target device IDs.
     * If any device is already locked, releases any partial locks acquired and returns the busy IDs.
     * Throws DeviceLockUnavailableException (fail closed) if locking cannot be guaranteed.
     *
     * @param list<int> $deviceIds
     * @return array{acquired:bool,busyDeviceIds:list<int>}
     */
    public function acquire(array $deviceIds, string $owner, int $ttlSeconds = 1800): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['acquired' => true, 'busyDeviceIds' => []];
        }

        $ttl = max(30, min(7200, $ttlSeconds));
        $acquired = [];
        $busy = [];

        try {
            foreach ($ids as $id) {
                if ($this->lockOne($id, $owner, $ttl)) {
                    $acquired[] = $id;
                } else {
                    $busy[] = $id;
                }
            }
        } catch (DeviceLockUnavailableException $e) {
            if ($acquired !== []) {
                try {
                    $this->release($acquired, $owner);
                } catch (\Throwable) {
                }
            }
            throw $e;
        }

        if ($busy !== []) {
            $this->release($acquired, $owner);

            return ['acquired' => false, 'busyDeviceIds' => $busy];
        }

        return ['acquired' => true, 'busyDeviceIds' => []];
    }

    /**
     * Read-only inspection of active lock owners for the given device IDs (used by the
     * Review-step dry-evaluate endpoint only; never acquires or affects fail-closed locks).
     *
     * @param list<int> $deviceIds
     * @return array<int,string> Map of busy device_id => owner
     */
    public function activeLocksFor(array $deviceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $now = time();
        $busy = [];

        foreach ($ids as $did) {
            if (isset($this->memoryLocks[$did]) && $this->memoryLocks[$did]['expires'] > $now) {
                $busy[$did] = $this->memoryLocks[$did]['owner'];
            }
        }

        if ($this->customLockBackend !== null) {
            // Custom backends don't expose a non-mutating peek API; skip probing to avoid side effects.
            return $busy;
        }

        if (class_exists(Cache::class)) {
            foreach ($ids as $did) {
                if (isset($busy[$did])) {
                    continue;
                }
                try {
                    $owner = Cache::get($this->cacheKey($did));
                    if (is_string($owner) && $owner !== '') {
                        $busy[$did] = $owner;
                    }
                } catch (\Throwable) {
                }
            }
        }

        if (class_exists(DB::class) && class_exists(Schema::class)) {
            try {
                if ($this->ensureTable()) {
                    $rows = DB::table(self::TABLE)
                        ->whereIn('device_id', $ids)
                        ->where('expires_at', '>', $now)
                        ->get(['device_id', 'owner']);
                    foreach ($rows as $row) {
                        $did = (int) $row->device_id;
                        if (! isset($busy[$did]) && is_string($row->owner) && $row->owner !== '') {
                            $busy[$did] = $row->owner;
                        }
                    }
                }
            } catch (\Throwable) {
            }
        }

        return $busy;
    }

    /** @param list<int> $deviceIds */
    public function release(array $deviceIds, string $owner): void
    {
        foreach ($deviceIds as $id) {
            $did = (int) $id;
            if ($did <= 0) {
                continue;
            }
            if ($this->customUnlockBackend !== null) {
                ($this->customUnlockBackend)($did, $owner);
                continue;
            }
            if (class_exists(Cache::class)) {
                try {
                    $key = $this->cacheKey($did);
                    if (Cache::get($key) === $owner) {
                        Cache::forget($key);
                    }
                } catch (\Throwable) {
                }
            }
            if (class_exists(DB::class) && class_exists(Schema::class)) {
                try {
                    if ($this->ensureTable()) {
                        DB::table(self::TABLE)
                            ->where('device_id', $did)
                            ->where('owner', substr($owner, 0, 64))
                            ->delete();
                    }
                } catch (\Throwable) {
                }
            }
            if (isset($this->memoryLocks[$did]) && $this->memoryLocks[$did]['owner'] === $owner) {
                unset($this->memoryLocks[$did]);
            }
        }
    }

    /**
     * Renew an active execution reservation lease while a Semaphore task is still running.
     *
     * @param list<int> $deviceIds
     */
    public function renew(array $deviceIds, string $owner, int $ttlSeconds = 1800): void
    {
        $ttl = max(30, min(7200, $ttlSeconds));
        $now = time();
        foreach ($deviceIds as $id) {
            $did = (int) $id;
            if ($did <= 0) {
                continue;
            }
            if (class_exists(Cache::class)) {
                try {
                    $key = $this->cacheKey($did);
                    if (Cache::get($key) === $owner) {
                        Cache::put($key, $owner, $ttl);
                    }
                } catch (\Throwable) {
                }
            }
            if (class_exists(DB::class) && class_exists(Schema::class)) {
                try {
                    if ($this->ensureTable()) {
                        DB::table(self::TABLE)
                            ->where('device_id', $did)
                            ->where('owner', substr($owner, 0, 64))
                            ->update(['expires_at' => $now + $ttl]);
                    }
                } catch (\Throwable) {
                }
            }
            if (isset($this->memoryLocks[$did]) && $this->memoryLocks[$did]['owner'] === $owner) {
                $this->memoryLocks[$did]['expires'] = $now + $ttl;
            }
        }
    }

    /**
     * Report live concurrency-lock backend health for the plugin health dashboard.
     *
     * @return array{status:string,backend:string,detail:string}
     */
    public function health(): array
    {
        $driver = '';
        if (function_exists('config')) {
            try {
                $driver = strtolower((string) config('cache.default', ''));
            } catch (\Throwable) {
                $driver = '';
            }
        }
        $nonShared = in_array($driver, ['file', 'array', 'null', 'none'], true);

        if (class_exists(Cache::class)) {
            try {
                $probeKey = 'librenms-semaphore-lock-health:'.bin2hex(random_bytes(4));
                if (Cache::add($probeKey, 'ok', 5)) {
                    Cache::forget($probeKey);
                    if ($nonShared) {
                        return [
                            'status' => 'degraded',
                            'backend' => "cache ({$driver})",
                            'detail' => "Cache driver '{$driver}' is not shared across hosts; configure Redis or database locks for multi-node safety.",
                        ];
                    }

                    return ['status' => 'ok', 'backend' => 'cache', 'detail' => 'Shared cache lock backend operational'];
                }
            } catch (\Throwable) {
                // Fall through to DB lock backend check.
            }
        }

        if (class_exists(DB::class) && class_exists(Schema::class)) {
            try {
                if ($this->ensureTable()) {
                    DB::table(self::TABLE)->limit(1)->count();

                    return ['status' => 'degraded', 'backend' => 'database', 'detail' => 'Cache unavailable; using database lock fallback'];
                }
            } catch (\Throwable) {
            }

            return ['status' => 'unavailable', 'backend' => 'none', 'detail' => 'Both cache and database lock backends are unavailable (fail-closed)'];
        }

        return ['status' => 'ok', 'backend' => 'memory', 'detail' => 'Standalone in-memory test backend'];
    }

    private function lockOne(int $deviceId, string $owner, int $ttl): bool
    {
        if ($this->customLockBackend !== null) {
            try {
                return (bool) ($this->customLockBackend)($deviceId, $owner, $ttl);
            } catch (DeviceLockUnavailableException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new DeviceLockUnavailableException('Device lock backend failed: '.$e->getMessage(), 0, $e);
            }
        }

        $hasLaravelRuntime = class_exists(Cache::class) || class_exists(DB::class);
        if (! $hasLaravelRuntime) {
            $now = time();
            if (isset($this->memoryLocks[$deviceId]) && $this->memoryLocks[$deviceId]['expires'] > $now) {
                return false;
            }
            $this->memoryLocks[$deviceId] = ['owner' => $owner, 'expires' => $now + $ttl];

            return true;
        }

        $cacheErr = null;
        if (class_exists(Cache::class)) {
            try {
                return (bool) Cache::add($this->cacheKey($deviceId), $owner, $ttl);
            } catch (\Throwable $e) {
                $cacheErr = $e;
            }
        }

        // Fallback to shared database lock table if Cache/Redis is unavailable.
        if (class_exists(DB::class) && class_exists(Schema::class)) {
            try {
                if (! $this->ensureTable()) {
                    throw new DeviceLockUnavailableException('Database lock table unavailable.', 0, $cacheErr);
                }
                $now = time();
                DB::table(self::TABLE)->where('device_id', $deviceId)->where('expires_at', '<=', $now)->delete();
                $inserted = DB::table(self::TABLE)->insertOrIgnore([
                    'device_id' => $deviceId,
                    'owner' => substr($owner, 0, 64),
                    'expires_at' => $now + $ttl,
                ]);

                return $inserted > 0;
            } catch (DeviceLockUnavailableException $e) {
                throw $e;
            } catch (\Throwable $dbErr) {
                throw new DeviceLockUnavailableException(
                    'Device concurrency lock unavailable (cache and database backends failed).',
                    0,
                    $dbErr
                );
            }
        }

        // Fail closed — never return true when locking backend failed.
        throw new DeviceLockUnavailableException(
            'Device concurrency lock backend is unavailable.',
            0,
            $cacheErr
        );
    }

    private function ensureTable(): bool
    {
        if (self::$tableChecked) {
            return true;
        }
        try {
            if (! Schema::hasTable(self::TABLE)) {
                return false;
            }
            self::$tableChecked = true;

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function cacheKey(int $deviceId): string
    {
        return "librenms-semaphore-dev-lock:{$deviceId}";
    }
}
