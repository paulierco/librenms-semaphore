<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreHttpException;
use LibreNMS\Plugins\Semaphore\Services\DeviceLockService;
use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
use LibreNMS\Plugins\Semaphore\Services\OxidizedService;
use LibreNMS\Plugins\Semaphore\Services\PostRunValidationService;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use PHPUnit\Framework\TestCase;

final class PostRunValidationFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__semaphore_test_config'] = [
            'semaphore.url' => 'https://sem.example.test',
            'semaphore.project_id' => '3',
            'semaphore.allow_http' => false,
            'semaphore.read_only_mode' => false,
            'semaphore.auto_validation' => true,
            'semaphore.validation_timeout_minutes' => 30,
            'semaphore.oxidized_url' => '',
            'semaphore.oxidized_auto_backup' => false,
            'semaphore.lock_ttl_seconds' => 1800,
        ];
        SqliteTestHarness::bootAndMigrate();
        $this->createLibreNmsTelemetryTables();
    }

    public function testMigrationAddsNullableDryRunWithoutDefaultFinishedAtAndRolloutId(): void
    {
        self::assertTrue(Schema::hasColumn('semaphore_runs', 'dry_run'));
        self::assertTrue(Schema::hasColumn('semaphore_runs', 'finished_at'));
        self::assertTrue(Schema::hasColumn('semaphore_runs', 'last_checked_at'));
        self::assertTrue(Schema::hasColumn('semaphore_runs', 'rollout_id'));

        // Inserting a legacy-style row without specifying dry_run MUST store NULL (no default).
        $id = DB::table(RunRecordStore::TABLE)->insertGetId([
            'project_id' => 3,
            'task_id' => 500,
            'template_id' => 1,
            'user_id' => 5,
            'username' => 'alice',
            'device_ids' => json_encode([10]),
            'status' => 'submitted',
            'validation_state' => 'not_run',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $row = DB::table(RunRecordStore::TABLE)->where('id', $id)->first();
        self::assertNotNull($row);
        self::assertNull($row->dry_run);
        self::assertNull($row->finished_at);
        self::assertNull($row->last_checked_at);
        self::assertNull($row->rollout_id);
    }

    public function testClosedBrowserFlowTickMarksTerminalReleasesLockWaitsForFreshPollThenValidates(): void
    {
        $now = time();
        $beforePoll = date('Y-m-d H:i:s', $now - 180);
        $taskEndIso = gmdate('Y-m-d\TH:i:s\Z', $now - 30);
        $taskEndExpected = date('Y-m-d H:i:s', $now - 30);
        $midJobPoll = date('Y-m-d H:i:s', $now - 60); // newer than beforePoll, STILL older than taskEnd!
        $freshPoll = date('Y-m-d H:i:s', $now + 120); // strictly newer than taskEnd

        DB::table('devices')->insert([
            'device_id' => 10,
            'hostname' => 'sw-access-01',
            'ip' => inet_pton('10.1.0.10'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos7',
            'version' => '8.10.93.R01',
            'last_polled' => $beforePoll,
        ]);

        $snapshots = new DeviceStateSnapshotService();
        $before = $snapshots->captureForDevices(\App\Models\Device::query()->whereIn('device_id', [10])->get());

        $lockMap = [];
        $locks = new DeviceLockService($this->makeMemoryLockBackend($lockMap), $this->makeMemoryUnlockBackend($lockMap));
        $runs = new RunRecordStore();
        $runUuid = RunRecordStore::generateUuid();
        self::assertTrue($locks->acquire([10], $runUuid, 1800)['acquired']);

        $recordId = $runs->createPending(3, 7, 5, 'alice', [10], null, [
            'run_uuid' => $runUuid,
            'dry_run' => false,
        ]);
        self::assertNotNull($recordId);
        $runs->saveBeforeSnapshot($recordId, $before);
        $runs->markSubmitted($recordId, 701);

        $fakeClient = $this->makeTaskStatusClient([
            701 => ['id' => 701, 'project_id' => 3, 'status' => 'success', 'end' => $taskEndIso],
        ]);
        $svc = new PostRunValidationService($runs, $locks, $snapshots, new TaskService($fakeClient));

        // Simulate a mid-job poll (after beforePoll, BEFORE taskEnd) — must still wait for a poll after finished_at
        DB::table('devices')->where('device_id', 10)->update(['last_polled' => $midJobPoll]);

        // Tick 1: closed browser -> detects terminal status, sets finished_at from Semaphore 'end', releases lock, queues pending
        $tick1 = $svc->tick($now);
        self::assertSame(1, $tick1['reconciled']);
        self::assertSame(1, $tick1['apiCalls']);
        self::assertSame(1, $tick1['stillPending']);
        self::assertSame(0, $tick1['validated']);

        // Lock MUST be released so another run can immediately acquire device 10
        self::assertArrayNotHasKey(10, $lockMap);
        self::assertTrue($locks->acquire([10], 'other-run', 60)['acquired']);
        $locks->release([10], 'other-run');

        $afterTick1 = $runs->findByTask(3, 701);
        self::assertNotNull($afterTick1);
        self::assertSame('success', $afterTick1['status']);
        self::assertSame($taskEndExpected, $afterTick1['finished_at']);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_PENDING, $afterTick1['validation_state']);

        // Tick 2: still stale poll, well within 30m timeout -> stays validation_pending, zero extra Semaphore API calls
        $tick2 = $svc->tick($now + 180);
        self::assertSame(0, $tick2['apiCalls']);
        self::assertSame(1, $tick2['stillPending']);
        self::assertSame(0, $tick2['validated']);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_PENDING, $runs->findByTask(3, 701)['validation_state']);

        // LibreNMS completes a fresh poll strictly after task end, observing upgraded firmware
        DB::table('devices')->where('device_id', 10)->update([
            'version' => '8.10.95.R02',
            'last_polled' => $freshPoll,
        ]);

        // Tick 3: fresh poll present -> finishes validation
        $tick3 = $svc->tick($now + 240);
        self::assertSame(1, $tick3['validated']);
        self::assertSame(0, $tick3['stillPending']);

        $final = $runs->findByTask(3, 701);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_SUCCESSFUL, $final['validation_state']);
        self::assertSame('passed', $final['validation_result']['verdict']);
        self::assertTrue($final['validation_result']['passed']);
        self::assertSame('8.10.93.R01', $final['validation_result']['devices'][0]['summary']['firmware_before']);
        self::assertSame('8.10.95.R02', $final['validation_result']['devices'][0]['summary']['firmware_after']);
    }

    public function testPendingValidationTimesOutToInconclusive(): void
    {
        $GLOBALS['__semaphore_test_config']['semaphore.validation_timeout_minutes'] = 30;
        $finishedTs = time();
        $stalePoll = date('Y-m-d H:i:s', $finishedTs - 120);

        DB::table('devices')->insert([
            'device_id' => 11,
            'hostname' => 'sw-slow-reboot',
            'ip' => inet_pton('10.1.0.11'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos6',
            'version' => '6.7.2',
            'last_polled' => $stalePoll,
            'last_ping' => date('Y-m-d H:i:s', $finishedTs + 300), // Up and pingable, just no fresh SNMP poll
        ]);

        $snapshots = new DeviceStateSnapshotService();
        $before = $snapshots->captureForDevices(\App\Models\Device::query()->whereIn('device_id', [11])->get());
        $runs = new RunRecordStore();
        $recordId = $runs->createPending(3, 7, 5, 'alice', [11], null, ['dry_run' => false]);
        $runs->saveBeforeSnapshot($recordId, $before);
        $runs->markSubmitted($recordId, 702);
        $runs->markTerminalStatus($recordId, 'success', date('Y-m-d H:i:s', $finishedTs));
        $runs->markValidationPending($recordId);

        $lockMap = [];
        $locks = new DeviceLockService($this->makeMemoryLockBackend($lockMap), $this->makeMemoryUnlockBackend($lockMap));
        $svc = new PostRunValidationService($runs, $locks, $snapshots, null);

        // At +29 minutes: still pending
        $beforeTimeout = $svc->tick($finishedTs + (29 * 60));
        self::assertSame(1, $beforeTimeout['stillPending']);
        self::assertSame(0, $beforeTimeout['inconclusive']);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_PENDING, $runs->findByTask(3, 702)['validation_state']);

        // At +30 minutes: marked inconclusive – no fresh poll
        $atTimeout = $svc->tick($finishedTs + (30 * 60));
        self::assertSame(1, $atTimeout['inconclusive']);
        self::assertSame(0, $atTimeout['stillPending']);

        $final = $runs->findByTask(3, 702);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_INCONCLUSIVE, $final['validation_state']);
        self::assertSame('inconclusive', $final['validation_result']['verdict']);
        self::assertFalse($final['validation_result']['passed']);
        self::assertStringContainsString('Inconclusive', (string) $final['validation_result']['inconclusiveReason']);
        self::assertSame(['sw-slow-reboot'], $final['validation_result']['staleDevices']);
    }

    public function testRebootingSwitchStaysPendingWhileDownThenValidatesOnceBackUpAndPolled(): void
    {
        $finishedTs = time();
        $beforePoll = date('Y-m-d H:i:s', $finishedTs - 120);

        DB::table('devices')->insert([
            'device_id' => 12,
            'hostname' => 'sw-reboot-ok',
            'ip' => inet_pton('10.1.0.12'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos7',
            'version' => '8.10.93',
            'last_polled' => $beforePoll,
            'last_ping' => $beforePoll,
        ]);

        $snapshots = new DeviceStateSnapshotService();
        $before = $snapshots->captureForDevices(\App\Models\Device::query()->whereIn('device_id', [12])->get());
        $runs = new RunRecordStore();
        $recordId = $runs->createPending(3, 7, 5, 'alice', [12], null, ['dry_run' => false]);
        $runs->saveBeforeSnapshot($recordId, $before);
        $runs->markSubmitted($recordId, 712);
        $runs->markTerminalStatus($recordId, 'success', date('Y-m-d H:i:s', $finishedTs));
        $runs->markValidationPending($recordId);

        $lockMap = [];
        $locks = new DeviceLockService($this->makeMemoryLockBackend($lockMap), $this->makeMemoryUnlockBackend($lockMap));
        $svc = new PostRunValidationService($runs, $locks, $snapshots, null);

        // Switch is rebooting: status=0 with last_ping > finished_at, last_polled still stale -> MUST stay pending
        DB::table('devices')->where('device_id', 12)->update([
            'status' => 0,
            'last_ping' => date('Y-m-d H:i:s', $finishedTs + 180),
        ]);

        $duringReboot = $svc->tick($finishedTs + 300);
        self::assertSame(1, $duringReboot['stillPending']);
        self::assertSame(0, $duringReboot['validated']);
        self::assertSame(0, $duringReboot['inconclusive']);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_PENDING, $runs->findByTask(3, 712)['validation_state']);

        // Switch comes back up after reboot and LibreNMS completes a fresh poll with upgraded firmware
        DB::table('devices')->where('device_id', 12)->update([
            'status' => 1,
            'version' => '8.10.95',
            'last_ping' => date('Y-m-d H:i:s', $finishedTs + 540),
            'last_polled' => date('Y-m-d H:i:s', $finishedTs + 600),
        ]);

        $afterRecovery = $svc->tick($finishedTs + 660);
        self::assertSame(1, $afterRecovery['validated']);
        self::assertSame(0, $afterRecovery['stillPending']);

        $final = $runs->findByTask(3, 712);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_SUCCESSFUL, $final['validation_state']);
        self::assertSame('passed', $final['validation_result']['verdict']);
        self::assertTrue($final['validation_result']['passed']);
        self::assertSame('8.10.95', $final['validation_result']['devices'][0]['summary']['firmware_after']);
    }

    public function testSwitchStillDownAtTimeoutFailsAsUnreachableInsteadOfInconclusive(): void
    {
        $GLOBALS['__semaphore_test_config']['semaphore.validation_timeout_minutes'] = 30;
        $finishedTs = time();
        $beforePoll = date('Y-m-d H:i:s', $finishedTs - 120);

        DB::table('devices')->insert([
            'device_id' => 13,
            'hostname' => 'sw-bricked-01',
            'ip' => inet_pton('10.1.0.13'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos7',
            'version' => '8.10.93',
            'last_polled' => $beforePoll,
            'last_ping' => $beforePoll,
        ]);

        $snapshots = new DeviceStateSnapshotService();
        $before = $snapshots->captureForDevices(\App\Models\Device::query()->whereIn('device_id', [13])->get());
        $runs = new RunRecordStore();
        $recordId = $runs->createPending(3, 7, 5, 'alice', [13], null, ['dry_run' => false]);
        $runs->saveBeforeSnapshot($recordId, $before);
        $runs->markSubmitted($recordId, 713);
        $runs->markTerminalStatus($recordId, 'success', date('Y-m-d H:i:s', $finishedTs));
        $runs->markValidationPending($recordId);

        $lockMap = [];
        $locks = new DeviceLockService($this->makeMemoryLockBackend($lockMap), $this->makeMemoryUnlockBackend($lockMap));
        $svc = new PostRunValidationService($runs, $locks, $snapshots, null);

        // Device goes down after the change and never comes back up (status=0, last_ping > finished_at, last_polled never updates)
        DB::table('devices')->where('device_id', 13)->update([
            'status' => 0,
            'last_ping' => date('Y-m-d H:i:s', $finishedTs + 600),
        ]);

        // Before timeout: stays pending (could still be rebooting)
        $beforeTimeout = $svc->tick($finishedTs + (25 * 60));
        self::assertSame(1, $beforeTimeout['stillPending']);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_PENDING, $runs->findByTask(3, 713)['validation_state']);

        // At timeout: MUST be FAILED ("Unreachable after change"), NOT inconclusive
        $atTimeout = $svc->tick($finishedTs + (30 * 60));
        self::assertSame(1, $atTimeout['validated']);
        self::assertSame(0, $atTimeout['inconclusive']);
        self::assertSame(0, $atTimeout['stillPending']);

        $final = $runs->findByTask(3, 713);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_FAILED, $final['validation_state']);
        self::assertSame('failed', $final['validation_result']['verdict']);
        self::assertFalse($final['validation_result']['passed']);
        self::assertStringContainsString('Unreachable after change', (string) $final['validation_result']['failureReason']);
        self::assertSame(['sw-bricked-01'], $final['validation_result']['unreachableDevices']);
    }

    public function testDryRunsNullDryRunRolloutsAndProtectedStatusesAreSkippedAndUntouched(): void
    {
        $now = time();
        DB::table('devices')->insert([
            'device_id' => 20,
            'hostname' => 'sw-guard-01',
            'ip' => inet_pton('10.1.0.20'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos7',
            'version' => '8.10.1',
            'last_polled' => date('Y-m-d H:i:s', $now + 60),
        ]);

        $snapshots = new DeviceStateSnapshotService();
        $before = $snapshots->captureForDevices(\App\Models\Device::query()->whereIn('device_id', [20])->get());
        $runs = new RunRecordStore();
        $lockMap = [];
        $locks = new DeviceLockService($this->makeMemoryLockBackend($lockMap), $this->makeMemoryUnlockBackend($lockMap));

        // 1. Dry-run (dry_run = true)
        $dryId = $runs->createPending(3, 7, 5, 'alice', [20], null, ['dry_run' => true]);
        $runs->saveBeforeSnapshot($dryId, $before);
        $runs->markSubmitted($dryId, 801);

        // 2. Older pre-migration run (dry_run = NULL)
        $nullId = $runs->createPending(3, 7, 5, 'alice', [20], null, []);
        $runs->saveBeforeSnapshot($nullId, $before);
        $runs->markSubmitted($nullId, 802);

        // 3. Rollout run via rollout_id
        $rolloutId = $runs->createPending(3, 7, 5, 'alice', [20], null, ['dry_run' => false, 'rollout_id' => 99]);
        $runs->saveBeforeSnapshot($rolloutId, $before);
        $runs->markSubmitted($rolloutId, 803);

        // 4. Legacy rollout run via idempotency_key prefix
        $legacyRolloutId = $runs->createPending(3, 7, 5, 'alice', [20], null, [
            'dry_run' => false,
            'idempotency_key' => 'rollout-44-wave-0-try-1',
        ]);
        $runs->saveBeforeSnapshot($legacyRolloutId, $before);
        $runs->markSubmitted($legacyRolloutId, 804);

        // 5. Protected statuses: limit_violation, ambiguous_timeout, failed_trigger
        $limitUuid = RunRecordStore::generateUuid();
        $locks->acquire([20], $limitUuid, 1800);
        $limitId = $runs->createPending(3, 7, 5, 'alice', [20], null, ['run_uuid' => $limitUuid, 'dry_run' => false]);
        $runs->saveBeforeSnapshot($limitId, $before);
        $runs->markSubmitted($limitId, 805);
        DB::table(RunRecordStore::TABLE)->where('id', $limitId)->update(['status' => 'limit_violation']);

        $ambigId = $runs->createPending(3, 7, 5, 'alice', [20], null, ['dry_run' => false]);
        $runs->saveBeforeSnapshot($ambigId, $before);
        $runs->markSubmitted($ambigId, 806);
        $runs->markAmbiguousTimeout($ambigId);

        $failTrigId = $runs->createPending(3, 7, 5, 'alice', [20], null, ['dry_run' => false]);
        $runs->saveBeforeSnapshot($failTrigId, $before);
        $runs->markFailedTrigger($failTrigId, false);

        $fakeClient = $this->makeTaskStatusClient([
            801 => ['id' => 801, 'project_id' => 3, 'status' => 'success'],
            802 => ['id' => 802, 'project_id' => 3, 'status' => 'success'],
            803 => ['id' => 803, 'project_id' => 3, 'status' => 'success'],
            804 => ['id' => 804, 'project_id' => 3, 'status' => 'success'],
            805 => ['id' => 805, 'project_id' => 3, 'status' => 'success'],
            806 => ['id' => 806, 'project_id' => 3, 'status' => 'success'],
        ]);
        $svc = new PostRunValidationService($runs, $locks, $snapshots, new TaskService($fakeClient));

        $res = $svc->tick($now);
        self::assertSame(0, $res['apiCalls'], 'Tick must not spend Semaphore API calls on dry-runs, NULL dry_run, rollouts, or protected runs');
        self::assertSame(0, $res['reconciled']);
        self::assertSame(0, $res['checkedPending']);
        self::assertSame(0, $res['validated']);

        // Direct finalizeTerminalRun on dry_run=true / dry_run=NULL / rollout MUST NOT queue validation
        self::assertFalse($svc->finalizeTerminalRun($runs->findByTask(3, 801), 'success', null, $now)['validationQueued']);
        self::assertFalse($svc->finalizeTerminalRun($runs->findByTask(3, 802), 'success', null, $now)['validationQueued']);
        self::assertFalse($svc->finalizeTerminalRun($runs->findByTask(3, 803), 'success', null, $now)['validationQueued']);
        self::assertFalse($svc->finalizeTerminalRun($runs->findByTask(3, 804), 'success', null, $now)['validationQueued']);
        self::assertSame('not_run', $runs->findByTask(3, 801)['validation_state']);
        self::assertSame('not_run', $runs->findByTask(3, 802)['validation_state']);
        self::assertSame('not_run', $runs->findByTask(3, 803)['validation_state']);
        self::assertSame('not_run', $runs->findByTask(3, 804)['validation_state']);

        // Protected statuses: during tick(), they are skipped completely so status & locks remain untouched
        self::assertSame('limit_violation', $runs->findByTask(3, 805)['status']);
        self::assertSame('not_run', $runs->findByTask(3, 805)['validation_state']);
        self::assertSame($limitUuid, $lockMap[20] ?? null, 'tick() must leave active limit_violation device lock held');

        // When show()/stop() calls finalizeTerminalRun() on a protected status, status and validation_state
        // MUST stay untouched, while the device lock IS released (no lock leak until TTL).
        $limitRec = $runs->findByTask(3, 805);
        $finLimit = $svc->finalizeTerminalRun($limitRec, 'stopped', null, $now);
        self::assertFalse($finLimit['transitioned']);
        self::assertTrue($finLimit['lockReleased']);
        self::assertFalse($finLimit['validationQueued']);
        self::assertFalse($runs->markTerminalStatus((int) $limitRec['id'], 'success'));
        self::assertSame('limit_violation', $runs->findByTask(3, 805)['status']);
        self::assertSame('not_run', $runs->findByTask(3, 805)['validation_state']);
        self::assertArrayNotHasKey(20, $lockMap, 'finalizeTerminalRun() must release device lock on terminal/stopped protected run');

        // Verify ambiguous_timeout also keeps status untouched while releasing its device lock on finalizeTerminalRun()
        $ambigRec = $runs->findByTask(3, 806);
        $locks->acquire([20], (string) $ambigRec['run_uuid'], 1800);
        $finAmbig = $svc->finalizeTerminalRun($ambigRec, 'success', null, $now);
        self::assertFalse($finAmbig['transitioned']);
        self::assertTrue($finAmbig['lockReleased']);
        self::assertFalse($finAmbig['validationQueued']);
        self::assertSame('ambiguous_timeout', DB::table(RunRecordStore::TABLE)->where('id', $ambigId)->value('status'));
        self::assertArrayNotHasKey(20, $lockMap);

        self::assertFalse($runs->markTerminalStatus($ambigId, 'success'));
        self::assertSame('ambiguous_timeout', DB::table(RunRecordStore::TABLE)->where('id', $ambigId)->value('status'));
        self::assertFalse($runs->markTerminalStatus($failTrigId, 'success'));
        self::assertSame('failed_trigger', DB::table(RunRecordStore::TABLE)->where('id', $failTrigId)->value('status'));
    }

    public function testTickRoundRobinsOpenRunsWithoutStarvationAndStopsAfter24HoursLoggingOnce(): void
    {
        $now = time();
        DB::table('devices')->insert([
            'device_id' => 45,
            'hostname' => 'sw-rr-01',
            'ip' => inet_pton('10.1.0.45'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos7',
            'version' => '8.10.95',
            'last_polled' => date('Y-m-d H:i:s', $now - 300),
            'last_ping' => date('Y-m-d H:i:s', $now - 300),
        ]);

        $snapshots = new DeviceStateSnapshotService();
        $before = $snapshots->captureForDevices(\App\Models\Device::query()->whereIn('device_id', [45])->get());
        $runs = new RunRecordStore();
        $lockMap = [];
        $locks = new DeviceLockService($this->makeMemoryLockBackend($lockMap), $this->makeMemoryUnlockBackend($lockMap));

        // Seed 2 expired runs older than 24h (one never checked, one checked at 23h)
        $exp1 = $runs->createPending(3, 7, 5, 'alice', [45], null, ['dry_run' => false]);
        $runs->saveBeforeSnapshot($exp1, $before);
        $runs->markSubmitted($exp1, 1001);
        DB::table(RunRecordStore::TABLE)->where('id', $exp1)->update([
            'created_at' => date('Y-m-d H:i:s', $now - (25 * 3600)),
            'last_checked_at' => null,
        ]);

        $exp2 = $runs->createPending(3, 7, 5, 'alice', [45], null, ['dry_run' => false]);
        $runs->saveBeforeSnapshot($exp2, $before);
        $runs->markSubmitted($exp2, 1002);
        DB::table(RunRecordStore::TABLE)->where('id', $exp2)->update([
            'created_at' => date('Y-m-d H:i:s', $now - (25 * 3600)),
            'last_checked_at' => date('Y-m-d H:i:s', $now - (2 * 3600)),
        ]);

        // Seed 12 recent open runs: 1..9 still running, 10 returns 404 (deleted task), 11..12 already succeeded
        $taskMap = [];
        for ($i = 1; $i <= 12; $i++) {
            $tid = 1100 + $i;
            $rid = $runs->createPending(3, 7, 5, 'alice', [45], null, ['dry_run' => false]);
            $runs->saveBeforeSnapshot($rid, $before);
            $runs->markSubmitted($rid, $tid);
            DB::table(RunRecordStore::TABLE)->where('id', $rid)->update([
                'created_at' => date('Y-m-d H:i:s', $now - 600),
            ]);
            if ($i <= 9) {
                $taskMap[$tid] = ['id' => $tid, 'project_id' => 3, 'status' => 'running'];
            } elseif ($i === 10) {
                $taskMap[$tid] = ['__throw_404' => true];
            } else {
                $taskMap[$tid] = ['id' => $tid, 'project_id' => 3, 'status' => 'success', 'end' => gmdate('Y-m-d\TH:i:s\Z', $now - 30)];
            }
        }

        $queriedIds = [];
        $fakeClient = new class($taskMap, $queriedIds) extends SemaphoreClient {
            /** @var array<int,array<string,mixed>> */
            private array $taskMap;
            /** @var list<int> */
            private array $queriedIds;

            /**
             * @param array<int,array<string,mixed>> $taskMap
             * @param list<int> $queriedIds
             */
            public function __construct(array $taskMap, array &$queriedIds)
            {
                $this->taskMap = $taskMap;
                $this->queriedIds = &$queriedIds;
            }

            public function get(string $path): array
            {
                if (preg_match('#^project/\d+/tasks/(\d+)$#', $path, $m)) {
                    $tid = (int) $m[1];
                    $this->queriedIds[] = $tid;
                    $entry = $this->taskMap[$tid] ?? ['id' => $tid, 'project_id' => 3, 'status' => 'running'];
                    if (! empty($entry['__throw_404'])) {
                        throw new SemaphoreHttpException('Task not found', 404);
                    }

                    return $entry;
                }

                return [];
            }
        };

        $svc = new PostRunValidationService($runs, $locks, $snapshots, new TaskService($fakeClient));
        $logger = Facade::getFacadeApplication()->make('log');

        // Tick 1: checks expired runs 1001 & 1002 once with Semaphore (still running -> leave untouched & log once),
        // then fills remaining API budget with unchecked open runs 1101..1108 (10 total calls).
        $t1 = $svc->tick($now);
        self::assertSame(10, $t1['apiCalls']);
        self::assertSame(0, $t1['reconciled']);
        self::assertContains(1001, $queriedIds);
        self::assertContains(1002, $queriedIds);
        self::assertNotNull($runs->findByTask(3, 1001)['last_checked_at']);
        self::assertNotNull($runs->findByTask(3, 1002)['last_checked_at']);

        $expiredWarningsAfterT1 = array_values(array_filter(
            $logger->warnings,
            static fn (array $w): bool => str_contains($w['message'], 'older than 24h')
        ));
        self::assertCount(2, $expiredWarningsAfterT1);

        // Tick 2 (1 minute later): expired runs 1001/1002 are NOT polled or logged again;
        // remaining unchecked open runs 1109..1112 (including 404 task 1110) are picked first,
        // reconciling 1111 & 1112 without starvation.
        $queriedIds = [];
        $t2 = $svc->tick($now + 60);
        self::assertSame(10, $t2['apiCalls']);
        self::assertSame(2, $t2['reconciled']);
        self::assertNotNull($runs->findByTask(3, 1110)['last_checked_at'], '404 task must still update last_checked_at so it moves to the back');
        self::assertSame('success', $runs->findByTask(3, 1111)['status']);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_PENDING, $runs->findByTask(3, 1111)['validation_state']);
        self::assertSame('success', $runs->findByTask(3, 1112)['status']);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_PENDING, $runs->findByTask(3, 1112)['validation_state']);
        self::assertNotContains(1001, $queriedIds);
        self::assertNotContains(1002, $queriedIds);

        $expiredWarningsAfterT2 = array_values(array_filter(
            $logger->warnings,
            static fn (array $w): bool => str_contains($w['message'], 'older than 24h')
        ));
        self::assertCount(2, $expiredWarningsAfterT2, 'Expired >24h open runs must be logged once only');
    }

    public function testPortDownDetectionLacpDownPsuFailedAndWarnTierAgainstSqliteTelemetry(): void
    {
        $t0 = strtotime('2026-12-30 10:00:00');
        $tEnd = $t0 + 60;
        $tAfter = $tEnd + 180;

        DB::table('devices')->insert([
            'device_id' => 30,
            'hostname' => 'sw-floor-3',
            'ip' => inet_pton('10.1.0.30'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos7',
            'version' => '8.10.93',
            'last_polled' => date('Y-m-d H:i:s', $t0),
        ]);

        // Seed 4 access ports + 1 LAG + 2 LACP member ports (all up)
        DB::table('ports')->insert([
            ['port_id' => 101, 'device_id' => 30, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'deleted' => 0, 'disabled' => 0],
            ['port_id' => 102, 'device_id' => 30, 'ifName' => '1/1/12', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'deleted' => 0, 'disabled' => 0],
            ['port_id' => 103, 'device_id' => 30, 'ifName' => '1/1/31', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'deleted' => 0, 'disabled' => 0],
            ['port_id' => 104, 'device_id' => 30, 'ifName' => '1/1/48', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'down', 'ifAdminStatus' => 'up', 'deleted' => 0, 'disabled' => 0],
            ['port_id' => 200, 'device_id' => 30, 'ifName' => 'lag1', 'ifType' => 'ieee8023adLag', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'deleted' => 0, 'disabled' => 0],
            ['port_id' => 201, 'device_id' => 30, 'ifName' => '1/1/49', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'deleted' => 0, 'disabled' => 0],
            ['port_id' => 202, 'device_id' => 30, 'ifName' => '1/1/50', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'deleted' => 0, 'disabled' => 0],
        ]);
        DB::table('ports_stack')->insert([
            ['device_id' => 30, 'high_port_id' => 200, 'low_port_id' => 201, 'ifStackStatus' => 'active'],
            ['device_id' => 30, 'high_port_id' => 200, 'low_port_id' => 202, 'ifStackStatus' => 'active'],
        ]);
        DB::table('sensors')->insert([
            ['device_id' => 30, 'sensor_class' => 'state', 'sensor_descr' => 'PSU 1 Status', 'sensor_alert' => 0],
            ['device_id' => 30, 'sensor_class' => 'state', 'sensor_descr' => 'PSU 2 Status', 'sensor_alert' => 0],
        ]);

        $snapshots = new DeviceStateSnapshotService();
        $before = $snapshots->captureForDevices(\App\Models\Device::query()->whereIn('device_id', [30])->get());
        self::assertSame(6, $before[30]['active_interfaces']);
        self::assertContains('1/1/12', $before[30]['up_interfaces']);
        self::assertContains('1/1/31', $before[30]['up_interfaces']);
        self::assertSame(2, $before[30]['lacp_members']);
        self::assertSame(0, $before[30]['lacp_down']);
        self::assertSame(2, $before[30]['psu_total']);
        self::assertSame(0, $before[30]['psu_failed']);

        // Scenario A: Ports 1/1/12, 1/1/31, and LACP member 1/1/50 go down, PSU 2 fails
        DB::table('ports')->whereIn('port_id', [102, 103, 202])->update(['ifOperStatus' => 'down']);
        DB::table('sensors')->where('sensor_descr', 'PSU 2 Status')->update(['sensor_alert' => 1]);
        DB::table('devices')->where('device_id', 30)->update(['last_polled' => date('Y-m-d H:i:s', $tAfter)]);

        $afterFail = $snapshots->captureForDevices(\App\Models\Device::query()->whereIn('device_id', [30])->get());
        self::assertSame(1, $afterFail[30]['lacp_members']);
        self::assertSame(1, $afterFail[30]['lacp_down']);
        self::assertSame(1, $afterFail[30]['psu_failed']);

        $diffFail = DeviceStateSnapshotService::compareSnapshots($before, $afterFail, ['finishedAt' => $tEnd]);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_FAILED, $diffFail['outcome']);
        self::assertSame('failed', $diffFail['verdict']);
        self::assertSame(['1/1/12', '1/1/31', '1/1/50'], $diffFail['devices'][0]['ports_down']);
        self::assertSame(3, $diffFail['devices'][0]['ports_down_total']);

        $mByKey = [];
        foreach ($diffFail['devices'][0]['metrics'] as $m) {
            $mByKey[$m['key']] = $m;
        }
        self::assertSame('fail', $mByKey['lacp_down']['status']);
        self::assertSame('fail', $mByKey['psu_failed']['status']);
        self::assertStringContainsString('1/1/12, 1/1/31, 1/1/50', (string) ($mByKey['active_interfaces']['detail'] ?? ''));

        // Scenario B (amber warning tier): restore 1/1/31, 1/1/50, PSU 2; keep 1/1/12 down while 1/1/48 comes up -> net count unchanged (6 -> 6)
        DB::table('ports')->whereIn('port_id', [103, 104, 202])->update(['ifOperStatus' => 'up']);
        DB::table('sensors')->where('sensor_descr', 'PSU 2 Status')->update(['sensor_alert' => 0]);

        $afterWarn = $snapshots->captureForDevices(\App\Models\Device::query()->whereIn('device_id', [30])->get());
        $diffWarn = DeviceStateSnapshotService::compareSnapshots($before, $afterWarn, ['finishedAt' => $tEnd]);
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_WARNINGS, $diffWarn['outcome']);
        self::assertSame('warnings', $diffWarn['verdict']);
        self::assertTrue($diffWarn['passed']);
        self::assertSame(0, $diffWarn['failedChecks']);
        self::assertSame(1, $diffWarn['warningChecks']);
        self::assertSame(['1/1/12'], $diffWarn['devices'][0]['ports_down']);

        // Scenario C (50-port diff cap): 60 up ports before -> 0 up after -> capped at 50 with total=60
        $manyBefore = [99 => [
            'device_id' => 99,
            'hostname' => 'sw-big',
            'snmp_reachable' => true,
            'last_polled' => date('Y-m-d H:i:s', $t0),
            'active_interfaces' => 60,
            'up_interfaces' => array_map(static fn (int $i): string => "1/1/{$i}", range(1, 60)),
            'lldp_neighbors' => 2,
            'critical_alerts' => 0,
        ]];
        $manyAfter = [99 => [
            'device_id' => 99,
            'hostname' => 'sw-big',
            'snmp_reachable' => true,
            'last_polled' => date('Y-m-d H:i:s', $tAfter),
            'active_interfaces' => 0,
            'up_interfaces' => [],
            'lldp_neighbors' => 2,
            'critical_alerts' => 0,
        ]];
        $diffCap = DeviceStateSnapshotService::compareSnapshots($manyBefore, $manyAfter, ['finishedAt' => $tEnd]);
        self::assertCount(50, $diffCap['devices'][0]['ports_down']);
        self::assertSame(60, $diffCap['devices'][0]['ports_down_total']);
    }

    public function testTickBoundsApiCallsAndTotalRunsAndRespectsReadOnlyModeForOxidized(): void
    {
        $now = time();
        DB::table('devices')->insert([
            'device_id' => 40,
            'hostname' => 'sw-batch-01',
            'ip' => inet_pton('10.1.0.40'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos7',
            'version' => '8.10.95',
            'last_polled' => date('Y-m-d H:i:s', $now + 120),
        ]);

        $snapshots = new DeviceStateSnapshotService();
        $before = $snapshots->captureForDevices(\App\Models\Device::query()->whereIn('device_id', [40])->get());
        $before[40]['last_polled'] = date('Y-m-d H:i:s', $now - 300);

        $runs = new RunRecordStore();
        $lockMap = [];
        $locks = new DeviceLockService($this->makeMemoryLockBackend($lockMap), $this->makeMemoryUnlockBackend($lockMap));

        // Seed 25 open runs (submitted, dry_run=false) to verify oldest-first + MAX_SEMAPHORE_API_CALLS_PER_TICK=10 cap
        $taskMap = [];
        for ($i = 1; $i <= 25; $i++) {
            $tid = 900 + $i;
            $rid = $runs->createPending(3, 7, 5, 'alice', [40], null, ['dry_run' => false]);
            $runs->saveBeforeSnapshot($rid, $before);
            $runs->markSubmitted($rid, $tid);
            $runs->saveOxidizedRevisions($rid, ['sw-batch-01' => ['before' => '1111111aaaa', 'after' => null]]);
            $taskMap[$tid] = ['id' => $tid, 'project_id' => 3, 'status' => 'success', 'end' => gmdate('Y-m-d\TH:i:s\Z', $now - 60)];
        }

        // Enable read_only_mode + oxidized_auto_backup: tick MUST NOT call PUT /node/next, but SHOULD still read diff lines
        $GLOBALS['__semaphore_test_config']['semaphore.read_only_mode'] = true;
        $GLOBALS['__semaphore_test_config']['semaphore.oxidized_auto_backup'] = true;
        $oxCalls = [];
        $fakeOxidized = new OxidizedService('https://oxidized.example.test', static function (string $method, string $url) use (&$oxCalls): array {
            $oxCalls[] = [$method, $url];
            if (str_contains($url, '/node/version.json')) {
                return ['status' => 200, 'body' => json_encode([['oid' => '2222222bbbb', 'date' => '2026-12-30T14:01:00Z', 'message' => 'updated']])];
            }
            if (str_contains($url, '/node/version/diffs')) {
                return ['status' => 200, 'body' => "--- a\n+++ b\n-vlan 10\n+vlan 20\n+vlan 30\n"];
            }

            return ['status' => 200, 'body' => 'ok'];
        });

        $fakeClient = $this->makeTaskStatusClient($taskMap);
        $svc = new PostRunValidationService($runs, $locks, $snapshots, new TaskService($fakeClient), $fakeOxidized);

        $res = $svc->tick($now);
        self::assertSame(PostRunValidationService::MAX_SEMAPHORE_API_CALLS_PER_TICK, $res['apiCalls']);
        self::assertSame(10, $res['reconciled']);
        // Remaining budget = 20 - 10 = 10 pending runs validated in same tick
        self::assertSame(10, $res['validated']);

        // Oldest 10 (tasks 901..910) were finalized and validated; task 911 is still submitted
        self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_SUCCESSFUL, $runs->findByTask(3, 901)['validation_state']);
        self::assertSame('submitted', $runs->findByTask(3, 911)['status']);

        // Oxidized diff lines recorded (3 changed lines: -vlan 10, +vlan 20, +vlan 30) and ZERO PUT backup calls in read_only_mode
        $firstRun = $runs->findByTask(3, 901);
        $oxSummary = OxidizedService::extractChangedSummary($firstRun['oxidized_revisions']);
        self::assertSame(3, $oxSummary['sw-batch-01']['changed_lines']);
        $putCalls = array_filter($oxCalls, static fn (array $c): bool => $c[0] === 'PUT');
        self::assertCount(0, $putCalls, 'read_only_mode must not trigger PUT /node/next Oxidized backups');
    }

    private function createLibreNmsTelemetryTables(): void
    {
        if (! Schema::hasTable('ports')) {
            Schema::create('ports', static function (Blueprint $table): void {
                $table->unsignedBigInteger('port_id')->primary();
                $table->unsignedBigInteger('device_id');
                $table->string('ifName', 128)->nullable();
                $table->string('ifType', 64)->nullable();
                $table->string('ifOperStatus', 32)->default('up');
                $table->string('ifAdminStatus', 32)->default('up');
                $table->unsignedBigInteger('ifInErrors')->default(0);
                $table->unsignedBigInteger('ifOutErrors')->default(0);
                $table->tinyInteger('deleted')->default(0);
                $table->tinyInteger('disabled')->default(0);
            });
        }
        if (! Schema::hasTable('ports_stack')) {
            Schema::create('ports_stack', static function (Blueprint $table): void {
                $table->unsignedBigInteger('device_id');
                $table->unsignedBigInteger('high_port_id');
                $table->unsignedBigInteger('low_port_id');
                $table->string('ifStackStatus', 32)->default('active');
            });
        }
        if (! Schema::hasTable('sensors')) {
            Schema::create('sensors', static function (Blueprint $table): void {
                $table->increments('sensor_id');
                $table->unsignedBigInteger('device_id');
                $table->string('sensor_class', 32);
                $table->string('sensor_descr', 128);
                $table->tinyInteger('sensor_alert')->default(0);
            });
        }
    }

    /** @param array<int,array<string,mixed>> $tasksById */
    private function makeTaskStatusClient(array $tasksById): SemaphoreClient
    {
        return new class($tasksById) extends SemaphoreClient {
            /** @var array<int,array<string,mixed>> */
            private array $tasksById;

            /** @param array<int,array<string,mixed>> $tasksById */
            public function __construct(array $tasksById)
            {
                $this->tasksById = $tasksById;
            }

            public function get(string $path): array
            {
                if (preg_match('#^project/\d+/tasks/(\d+)$#', $path, $m)) {
                    $tid = (int) $m[1];

                    return $this->tasksById[$tid] ?? ['id' => $tid, 'project_id' => 3, 'status' => 'running'];
                }

                return [];
            }
        };
    }

    /** @param array<int,string> $lockMap */
    private function makeMemoryLockBackend(array &$lockMap): callable
    {
        return static function (int $deviceId, string $owner) use (&$lockMap): bool {
            if (isset($lockMap[$deviceId])) {
                return false;
            }
            $lockMap[$deviceId] = $owner;

            return true;
        };
    }

    /** @param array<int,string> $lockMap */
    private function makeMemoryUnlockBackend(array &$lockMap): callable
    {
        return static function (int $deviceId, string $owner) use (&$lockMap): void {
            if (($lockMap[$deviceId] ?? null) === $owner) {
                unset($lockMap[$deviceId]);
            }
        };
    }
}
