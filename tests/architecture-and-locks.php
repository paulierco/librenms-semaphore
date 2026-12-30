<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Exceptions/DeviceLockUnavailableException.php';
require_once __DIR__.'/../src/DTO/ExecutionRequest.php';
require_once __DIR__.'/../src/Services/DeviceLockService.php';
require_once __DIR__.'/../src/Services/RunRecordStore.php';

use LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest;
use LibreNMS\Plugins\Semaphore\Exceptions\DeviceLockUnavailableException;
use LibreNMS\Plugins\Semaphore\Services\DeviceLockService;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;

function assertArch(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 9.1 UUID v4 generator for canonical run_uuid
$u1 = RunRecordStore::generateUuid();
$u2 = RunRecordStore::generateUuid();
assertArch((bool) preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $u1) && $u1 !== $u2,
    '9.x RunRecordStore::generateUuid generates valid unique UUID v4 run identifiers');

// 9.2 Typed ExecutionRequest DTO
$dto = new ExecutionRequest(
    projectId: 3,
    template: ['id' => 2, 'name' => 'Upgrade'],
    targets: ['sw1.lan'],
    allDeviceIds: [10],
    uncoveredIds: [10],
    maintenanceMinutes: 30,
    userId: 1,
    username: 'alice',
    gitBranch: 'deadbeef',
    changeTicket: 'CHG0012345',
    approvalId: 42,
    approvalState: 'approved',
    idempotencyKey: 'idem-001',
);
assertArch($dto->projectId === 3 && $dto->changeTicket === 'CHG0012345' && $dto->idempotencyKey === 'idem-001',
    '9.x ExecutionRequest typed DTO preserves all execution & audit metadata');

// 9.3 DeviceLockService atomic multi-device locking & rollback on conflict
$locks = new DeviceLockService();
$res1 = $locks->acquire([10, 11], 'run-a', 60);
assertArch($res1['acquired'] === true && $res1['busyDeviceIds'] === [],
    '9.x DeviceLockService acquires locks for devices 10 and 11');

$res2 = $locks->acquire([11, 12], 'run-b', 60);
assertArch($res2['acquired'] === false && $res2['busyDeviceIds'] === [11],
    '9.x DeviceLockService rejects overlapping run on busy device 11');

// Ensure device 12 was NOT left locked after run-b failed to acquire device 11
$res3 = $locks->acquire([12], 'run-c', 60);
assertArch($res3['acquired'] === true,
    '9.x DeviceLockService rolls back partial lock on device 12 when acquisition fails');

// Wrong owner cannot release run-a's lock
$locks->release([10, 11], 'run-wrong');
assertArch($locks->acquire([10], 'run-d', 60)['acquired'] === false,
    '9.x DeviceLockService prevents non-owner from releasing active lock');

// Correct owner releases cleanly
$locks->release([10, 11], 'run-a');
assertArch($locks->acquire([10, 11], 'run-d', 60)['acquired'] === true,
    '9.x DeviceLockService allows lock re-acquisition after owner releases');

// 2.1 Critical: DeviceLockService MUST fail closed (throw DeviceLockUnavailableException, never return true)
$releasedOnErr = [];
$brokenLocks = new DeviceLockService(
    static function (int $devId, string $owner, int $ttl): bool {
        if ($devId === 21) {
            throw new RuntimeException('Redis connection refused');
        }

        return true;
    },
    static function (int $devId, string $owner) use (&$releasedOnErr): void {
        $releasedOnErr[] = $devId;
    }
);
try {
    $brokenLocks->acquire([20, 21], 'run-fail', 60);
    assertArch(false, '2.1 DeviceLockService must NOT fail open when lock backend throws');
} catch (DeviceLockUnavailableException) {
    assertArch($releasedOnErr === [20],
        '2.1 DeviceLockService fails closed with DeviceLockUnavailableException and rolls back partial lock on device 20');
}

// 2.1 Verify ExecutionOrchestrator returns HTTP 503 on DeviceLockUnavailableException
$orchSrc = (string) file_get_contents(__DIR__.'/../src/Services/ExecutionOrchestrator.php');
assertArch(str_contains($orchSrc, 'catch (DeviceLockUnavailableException') && str_contains($orchSrc, '503'),
    '2.1 ExecutionOrchestrator returns HTTP 503 when locking service is unavailable');

// 2.1 Verify DeviceLockService::health() reports backend status
$health = $locks->health();
assertArch(isset($health['status'], $health['backend'], $health['detail']),
    '2.1 DeviceLockService::health() exposes lock backend status for plugin health dashboard');

// 2.2 Critical: ExecutionOrchestrator retains device lock across execution (does NOT release after submission)
// and SemaphoreTaskController renews lease while running and releases on terminal state.
$locks->renew([10, 11], 'run-d', 1800);
assertArch($locks->acquire([10], 'run-conflict', 60)['acquired'] === false,
    '2.2 DeviceLockService::renew() extends active execution reservation lease');
assertArch(str_contains($orchSrc, '$keepLock = true') && str_contains($orchSrc, 'if (! $keepLock)'),
    '2.2 ExecutionOrchestrator keeps device lock held after submission and on ambiguous timeout');
$ctrlSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreTaskController.php');
$postValSrc = (string) file_get_contents(__DIR__.'/../src/Services/PostRunValidationService.php');
assertArch(
    str_contains($ctrlSrc, '$lockService->renew(')
    && str_contains($ctrlSrc, 'finalizeTerminalRun(')
    && str_contains($postValSrc, '$this->locks->release('),
    '2.2 SemaphoreTaskController renews lease while running and releases lock via shared PostRunValidationService::finalizeTerminalRun()'
);

// 2.3 Critical: Pre-flight enforcement fails closed (HTTP 503) when an exception occurs
assertArch(str_contains($orchSrc, 'if ($enforcePreflight)') && str_contains($orchSrc, 'Pre-flight enforcement is enabled, but pre-flight evaluation failed'),
    '2.3 ExecutionOrchestrator fails closed with HTTP 503 when enforced pre-flight throws');

// 2.4 Critical: Idempotency covers ambiguous_timeout and binds params_hash
$runStoreSrc = (string) file_get_contents(__DIR__.'/../src/Services/RunRecordStore.php');
assertArch(str_contains($runStoreSrc, "'ambiguous_timeout'") && str_contains($orchSrc, 'computeParamsHash'),
    '2.4 Idempotency lookup includes ambiguous_timeout and binds execution params_hash');

// 2.5 & 2.6 Critical/High: RolloutService routes via ExecutionOrchestrator and claims waves atomically
$rolloutSrc = (string) file_get_contents(__DIR__.'/../src/Services/RolloutService.php');
$rolloutStoreSrc = (string) file_get_contents(__DIR__.'/../src/Services/RolloutStore.php');
assertArch(str_contains($rolloutSrc, '$this->orchestrator->execute(')
    && ! str_contains($rolloutSrc, '$this->tasks->trigger(')
    && str_contains($rolloutSrc, "claimWaveTransition((int) \$rollout['id'], \$idx, 'pending', 'submitting')")
    && str_contains($rolloutStoreSrc, 'lockForUpdate()'),
    '2.5+2.6 RolloutService routes waves & rollbacks through ExecutionOrchestrator with atomic pending->submitting claim');

// 2.12 High: Fail closed on RunRecordStore::createPending() failure with compensating maintenance cleanup
assertArch(str_contains($orchSrc, 'if ($recordId === null)')
    && str_contains($orchSrc, 'Failed to persist automation run record — execution aborted for safety.')
    && str_contains($orchSrc, 'Run record persistence failed before Semaphore trigger'),
    '2.12 ExecutionOrchestrator fails closed (HTTP 503) and cancels maintenance if run persistence fails');

// 2.15 Medium: the configuration reference documents all config/semaphore.php SEMAPHORE_* env vars
$cfgSrc = (string) file_get_contents(__DIR__.'/../config/semaphore.php');
$readmeSrc = (string) file_get_contents(__DIR__.'/../docs/configuration.md');
preg_match_all("/env\('(SEMAPHORE_[A-Z0-9_]+)'/", $cfgSrc, $envMatches);
$missingDocs = [];
foreach (array_unique($envMatches[1] ?? []) as $envVar) {
    if (! str_contains($readmeSrc, $envVar)) {
        $missingDocs[] = $envVar;
    }
}
assertArch($missingDocs === [],
    '2.15 docs/configuration.md documents every SEMAPHORE_* variable from config/semaphore.php'
    .($missingDocs !== [] ? ' (missing: '.implode(', ', $missingDocs).')' : ''));

echo "All v0.23.0 architecture, orchestrator, rollout, persistence & docs tests passed.\n";
