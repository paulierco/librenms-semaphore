<?php

declare(strict_types=1);

require_once __DIR__.'/../src/DTO/ExecutionRequest.php';
require_once __DIR__.'/../src/Services/DeviceLockService.php';
require_once __DIR__.'/../src/Services/RunRecordStore.php';

use LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest;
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

echo "All v0.20.0 architecture & device locking tests passed.\n";
