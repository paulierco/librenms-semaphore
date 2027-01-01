<?php

declare(strict_types=1);

namespace {
    if (! function_exists('abort_unless')) {
        function abort_unless(bool $boolean, int $code = 404, string $message = ''): void
        {
            if (! $boolean) {
                throw new \RuntimeException("HTTP {$code}" . ($message !== '' ? ": {$message}" : ''));
            }
        }
    }

    if (! function_exists('redirect')) {
        function redirect(): object
        {
            return new class {
                public function back(): object
                {
                    return new class {
                        public function with(string $key, mixed $value): \Illuminate\Http\RedirectResponse
                        {
                            return new \Illuminate\Http\RedirectResponse('/');
                        }

                        public function withInput(): self
                        {
                            return $this;
                        }
                    };
                }
            };
        }
    }
}

namespace LibreNMS\Plugins\Semaphore\Tests {

    use App\Models\Device;
    use App\Models\Plugin;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Facade;
    use Illuminate\Support\Facades\Schema;
    use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreComplianceController;
    use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreFirmwareController;
    use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreTaskController;
    use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
    use LibreNMS\Plugins\Semaphore\Services\DeviceLockService;
    use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
    use LibreNMS\Plugins\Semaphore\Services\FirmwarePolicyStore;
    use LibreNMS\Plugins\Semaphore\Services\PostRunValidationService;
    use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
    use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
    use LibreNMS\Plugins\Semaphore\Services\SettingsService;
    use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
    use LibreNMS\Plugins\Semaphore\Services\TaskService;
    use PHPUnit\Framework\TestCase;
    use RuntimeException;

    final class PerfAndIntegrityTest extends TestCase
    {
        protected function setUp(): void
        {
            parent::setUp();
            $GLOBALS['__semaphore_test_config'] = [
                'semaphore.url' => 'https://sem.example.test',
                'semaphore.token' => 'test-token',
                'semaphore.project_id' => '3',
                'semaphore.allow_http' => false,
                'semaphore.read_only_mode' => false,
                'semaphore.auto_validation' => true,
                'semaphore.validation_timeout_minutes' => 30,
                'semaphore.oxidized_url' => '',
                'semaphore.oxidized_auto_backup' => false,
                'semaphore.lock_ttl_seconds' => 1800,
                'semaphore.target_field' => 'hostname',
            ];
            SqliteTestHarness::bootAndMigrate();
            $this->ensureSupportTables();
            $this->installAuthorizeGate();
        }

        public function testGetResultsIsReadOnlyAndPostPersistResultsWritesDeviceResults(): void
        {
            DB::table('devices')->insert([
                'device_id' => 10,
                'hostname' => 'sw-res-01',
                'ip' => inet_pton('10.2.0.10'),
                'status' => 1,
                'disabled' => 0,
                'os' => 'aos7',
                'version' => '8.10.93',
            ]);

            $runs = new RunRecordStore();
            $recordId = $runs->createPending(3, 7, 5, 'alice', [10], null, ['dry_run' => false]);
            self::assertNotNull($recordId);
            $runs->markSubmitted($recordId, 9001);
            $runs->markTerminalStatus($recordId, 'success', gmdate('Y-m-d H:i:s'));

            $fakeClient = new class extends SemaphoreClient {
                public function __construct() {}

                public function get(string $path): array
                {
                    if ($path === 'project/3/tasks/9001') {
                        return [
                            'id' => 9001,
                            'project_id' => 3,
                            'template_id' => 7,
                            'status' => 'success',
                            'limit' => 'sw-res-01',
                        ];
                    }
                    if ($path === 'project/3/tasks/9001/output') {
                        return [
                            ['task_id' => 9001, 'output' => "PLAY RECAP *****\nsw-res-01 : ok=2 changed=1 unreachable=0 failed=0\n"],
                        ];
                    }

                    return [];
                }
            };

            $taskService = new TaskService($fakeClient);
            $taskAuth = new TaskAuthorizationService($runs);
            $controller = new SemaphoreTaskController();

            $user = (object) ['user_id' => 5, 'username' => 'alice', 'level' => 10];
            $reqGet = Request::create('/plugin/semaphore/tasks/9001/results?project=3', 'GET');
            $reqGet->setUserResolver(static fn () => $user);

            // GET must NOT persist device_results
            $getRes = $controller->results(9001, $reqGet, $taskService, $taskAuth, $runs);
            self::assertSame(200, $getRes->getStatusCode());
            self::assertNull(DB::table(RunRecordStore::TABLE)->where('id', $recordId)->value('device_results'));

            // POST must persist device_results
            $reqPost = Request::create('/plugin/semaphore/tasks/9001/results/persist?project=3', 'POST');
            $reqPost->setUserResolver(static fn () => $user);
            $postRes = $controller->persistResults(9001, $reqPost, $taskService, $taskAuth, $runs);
            self::assertSame(200, $postRes->getStatusCode());
            $postData = $postRes->getData(true);
            self::assertTrue($postData['persisted']);

            $stored = DB::table(RunRecordStore::TABLE)->where('id', $recordId)->value('device_results');
            self::assertNotNull($stored);
            $decoded = json_decode((string) $stored, true);
            self::assertIsArray($decoded);
            self::assertNotEmpty($decoded['devices'] ?? []);
            self::assertSame('sw-res-01', $decoded['devices'][0]['hostname']);
        }

        public function testSettingsServiceCachesRawDbSettingsAndInvalidatesOnSaveAndReset(): void
        {
            Plugin::query()->insert([
                'plugin_name' => SemaphoreServiceProvider::NAME,
                'plugin_active' => 1,
                'settings' => json_encode(['url' => 'https://cached-1.example.test', 'project_id' => '1']),
            ]);

            Cache::forget(SettingsService::CACHE_KEY);
            DB::connection()->flushQueryLog();
            DB::connection()->enableQueryLog();

            $first = SettingsService::loadRawDbSettings();
            self::assertSame('https://cached-1.example.test', $first['url']);
            $queriesAfterFirst = count(DB::connection()->getQueryLog());
            self::assertSame(1, $queriesAfterFirst);

            // Second read must hit cache (0 additional DB queries)
            $second = SettingsService::loadRawDbSettings();
            self::assertSame('https://cached-1.example.test', $second['url']);
            self::assertCount($queriesAfterFirst, DB::connection()->getQueryLog());

            // save() must clear cache and return updated settings on next load
            $svc = new SettingsService();
            $svc->save(['url' => 'https://cached-2.example.test', 'project_id' => '2']);
            self::assertNull(Cache::get(SettingsService::CACHE_KEY));
            $afterSave = SettingsService::loadRawDbSettings();
            self::assertSame('https://cached-2.example.test', $afterSave['url']);

            // resetToEnv() must also clear cache
            $svc->resetToEnv();
            self::assertNull(Cache::get(SettingsService::CACHE_KEY));
            $afterReset = SettingsService::loadRawDbSettings();
            self::assertSame([], $afterReset);
        }

        public function testChangeReportUsesBoundedQueriesFor200Rows(): void
        {
            $devices = [];
            for ($i = 1; $i <= 20; $i++) {
                $devices[] = [
                    'device_id' => $i,
                    'hostname' => "sw-batch-{$i}",
                    'ip' => inet_pton("10.3.0.{$i}"),
                    'status' => 1,
                    'disabled' => 0,
                    'os' => 'aos7',
                    'version' => '8.10.1',
                ];
            }
            DB::table('devices')->insert($devices);

            $now = gmdate('Y-m-d H:i:s');
            $runs = [];
            for ($r = 1; $r <= 200; $r++) {
                $devId = (($r - 1) % 20) + 1;
                $runs[] = [
                    'run_uuid' => sprintf('run-%04d', $r),
                    'project_id' => 3,
                    'template_id' => 7,
                    'task_id' => 2000 + $r,
                    'user_id' => 5,
                    'username' => 'alice',
                    'device_ids' => json_encode([$devId]),
                    'status' => 'success',
                    'validation_state' => 'validation_successful',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table(RunRecordStore::TABLE)->insert($runs);

            // Scoped (non-admin) user who can only view even device IDs
            $user = (object) ['user_id' => 5, 'username' => 'alice', 'level' => 5];
            $gate = Facade::getFacadeApplication()->make('gate');
            $gate->policy = static function (object $u, string $ability, mixed $subject): bool {
                if ($ability === 'viewAny') {
                    return true;
                }
                if ($ability === 'view' && $subject instanceof Device) {
                    return ((int) $subject->device_id) % 2 === 0;
                }

                return false;
            };

            $req = Request::create('/plugin/semaphore/compliance/change-report?format=json&limit=200', 'GET');
            $req->setUserResolver(static fn () => $user);

            DB::connection()->flushQueryLog();
            DB::connection()->enableQueryLog();

            $controller = new SemaphoreComplianceController();
            $res = $controller->changeReport($req, new TaskAuthorizationService(new RunRecordStore()));
            $queryCount = count(DB::connection()->getQueryLog());

            self::assertSame(200, $res->getStatusCode());
            $payload = $res->getData(true);
            self::assertSame(100, $payload['count'], 'Only the 100 runs targeting even device IDs should be visible');
            self::assertLessThanOrEqual(5, $queryCount, "Expected bounded queries (<=5) for 200 rows, got {$queryCount}");
        }

        public function testFirmwareImportRollsBackEntireTransactionWhenRowThreeFails(): void
        {
            $catalog = json_encode([
                ['os' => 'aos7', 'model_pattern' => 'OS6860', 'approved_version' => '8.10.1.R01'],
                ['os' => 'aos7', 'model_pattern' => 'OS6900', 'approved_version' => '8.10.1.R01'],
                ['os' => 'aos8', 'model_pattern' => 'OS6865', 'approved_version' => '8.10.2.R01'],
            ], JSON_THROW_ON_ERROR);

            $failingStore = new class extends FirmwarePolicyStore {
                private int $calls = 0;

                public function upsert(array $policy): array
                {
                    $this->calls++;
                    if ($this->calls === 3) {
                        throw new RuntimeException('Simulated DB constraint failure on row 3');
                    }

                    return parent::upsert($policy);
                }
            };

            $req = Request::create('/plugin/semaphore/firmware/import', 'POST', ['catalog' => $catalog], [], [], [
                'HTTP_ACCEPT' => 'application/json',
            ]);
            $req->setUserResolver(static fn () => (object) ['user_id' => 1, 'username' => 'admin', 'level' => 10]);

            $controller = new SemaphoreFirmwareController();
            $res = $controller->import($req, $failingStore);
            self::assertSame(500, $res->getStatusCode());

            self::assertSame(0, DB::table(FirmwarePolicyStore::TABLE)->count(), 'Transaction must roll back rows 1 and 2 when row 3 fails');
        }

        public function testExpiredOpenRunChecksSemaphoreBeforeActingAllFourCases(): void
        {
            $now = time();
            $createdOld = date('Y-m-d H:i:s', $now - (26 * 3600));
            DB::table('devices')->insert([
                'device_id' => 50,
                'hostname' => 'sw-lost-01',
                'ip' => inet_pton('10.4.0.50'),
                'status' => 1,
                'disabled' => 0,
                'os' => 'aos7',
                'version' => '8.10.1',
                'last_polled' => date('Y-m-d H:i:s', $now - 300),
            ]);

            $lockMap = [];
            $locks = new DeviceLockService(
                static function (int $id, string $owner, int $ttl) use (&$lockMap): bool {
                    if (isset($lockMap[$id])) {
                        return false;
                    }
                    $lockMap[$id] = $owner;

                    return true;
                },
                static function (int $id, string $owner) use (&$lockMap): void {
                    if (($lockMap[$id] ?? null) === $owner) {
                        unset($lockMap[$id]);
                    }
                }
            );

            $runs = new RunRecordStore();
            $mkExpired = static function (int $taskId, int $devId, string $uuid) use ($runs, $createdOld): int {
                $rid = $runs->createPending(3, 7, 5, 'alice', [$devId], null, [
                    'run_uuid' => $uuid,
                    'dry_run' => false,
                ]);
                self::assertNotNull($rid);
                $runs->markSubmitted($rid, $taskId);
                DB::table(RunRecordStore::TABLE)->where('id', $rid)->update([
                    'created_at' => $createdOld,
                    'last_checked_at' => null,
                ]);

                return $rid;
            };

            $taskMap = [
                5044 => ['__throw_404' => true],
                5045 => ['id' => 5045, 'project_id' => 3, 'status' => 'success', 'end' => gmdate('Y-m-d\TH:i:s\Z', $now - 60)],
                5046 => ['id' => 5046, 'project_id' => 3, 'status' => 'running'],
                5047 => ['__throw_unreachable' => true],
            ];
            $fakeClient = new class($taskMap) extends SemaphoreClient {
                /** @param array<int,array<string,mixed>> $map */
                public function __construct(private array $map) {}

                public function get(string $path): array
                {
                    if (preg_match('#^project/\d+/tasks/(\d+)$#', $path, $m)) {
                        $tid = (int) $m[1];
                        $entry = $this->map[$tid] ?? [];
                        if (! empty($entry['__throw_404'])) {
                            throw new \LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreHttpException('Task not found', 404);
                        }
                        if (! empty($entry['__throw_unreachable'])) {
                            throw new \RuntimeException('Connection refused');
                        }

                        return $entry;
                    }

                    return [];
                }
            };
            $svc = new PostRunValidationService($runs, $locks, new DeviceStateSnapshotService(), new TaskService($fakeClient));

            // 1. 404 -> marked 'lost' and lock released
            $u1 = RunRecordStore::generateUuid();
            self::assertTrue($locks->acquire([50], $u1, 1800)['acquired']);
            $mkExpired(5044, 50, $u1);
            $svc->tick($now);
            self::assertSame('lost', $runs->findByTask(3, 5044)['status']);
            self::assertArrayNotHasKey(50, $lockMap, '404 must release lock');

            // 2. Finished (success) -> normal terminal handling + lock released
            $u2 = RunRecordStore::generateUuid();
            self::assertTrue($locks->acquire([50], $u2, 1800)['acquired']);
            $mkExpired(5045, 50, $u2);
            $svc->tick($now);
            self::assertSame('success', $runs->findByTask(3, 5045)['status']);
            self::assertArrayNotHasKey(50, $lockMap, 'Finished task must release lock');

            // 3. Still running/waiting -> run and lock untouched, logged once
            $u3 = RunRecordStore::generateUuid();
            self::assertTrue($locks->acquire([50], $u3, 1800)['acquired']);
            $mkExpired(5046, 50, $u3);
            $svc->tick($now);
            self::assertSame('submitted', $runs->findByTask(3, 5046)['status']);
            self::assertSame($u3, $lockMap[50] ?? null, 'Still-running task must keep its lock');
            self::assertNotNull($runs->findByTask(3, 5046)['last_checked_at'], 'Must stamp last_checked_at so it logs once');

            // Release lock manually for case 4
            $locks->release([50], $u3);

            // 4. Semaphore unreachable -> change nothing this tick
            $u4 = RunRecordStore::generateUuid();
            self::assertTrue($locks->acquire([50], $u4, 1800)['acquired']);
            $mkExpired(5047, 50, $u4);
            $res4 = $svc->tick($now);
            self::assertSame('submitted', $runs->findByTask(3, 5047)['status']);
            self::assertSame($u4, $lockMap[50] ?? null, 'Unreachable Semaphore must NOT release lock');
            self::assertNull($runs->findByTask(3, 5047)['last_checked_at'], 'Unreachable Semaphore must leave last_checked_at untouched');
            self::assertNotEmpty($res4['errors']);
        }

        public function testExpiredStillRunningRunRechecksHourlyAndLegacyTouchedRunStillRechecks(): void
        {
            $now = time();
            DB::table('devices')->insert([
                'device_id' => 51,
                'hostname' => 'sw-long-01',
                'ip' => inet_pton('10.4.0.51'),
                'status' => 1,
                'disabled' => 0,
                'os' => 'aos7',
                'version' => '8.10.1',
                'last_polled' => date('Y-m-d H:i:s', $now - 300),
            ]);

            $lockMap = [];
            $locks = new DeviceLockService(
                static function (int $id, string $owner, int $ttl) use (&$lockMap): bool {
                    if (isset($lockMap[$id])) {
                        return false;
                    }
                    $lockMap[$id] = $owner;

                    return true;
                },
                static function (int $id, string $owner) use (&$lockMap): void {
                    if (($lockMap[$id] ?? null) === $owner) {
                        unset($lockMap[$id]);
                    }
                }
            );

            $runs = new RunRecordStore();
            // Run A: >24h old, never checked yet
            $uuidA = RunRecordStore::generateUuid();
            self::assertTrue($locks->acquire([51], $uuidA, 1800)['acquired']);
            $ridA = $runs->createPending(3, 7, 5, 'alice', [51], null, ['run_uuid' => $uuidA, 'dry_run' => false]);
            $runs->markSubmitted($ridA, 5091);
            DB::table(RunRecordStore::TABLE)->where('id', $ridA)->update([
                'created_at' => date('Y-m-d H:i:s', $now - (26 * 3600)),
                'last_checked_at' => null,
            ]);

            // Run B: legacy-touched (>24h old, last_checked_at already >24h after created_at, 2h ago)
            $ridB = $runs->createPending(3, 7, 5, 'alice', [51], null, ['dry_run' => false]);
            $runs->markSubmitted($ridB, 5092);
            DB::table(RunRecordStore::TABLE)->where('id', $ridB)->update([
                'created_at' => date('Y-m-d H:i:s', $now - (30 * 3600)),
                'last_checked_at' => date('Y-m-d H:i:s', $now - (2 * 3600)), // 28h after created_at (>24h), 2h ago
            ]);

            $state = [
                5091 => 'running',
                5092 => 'success',
            ];
            $calls = [];
            $fakeClient = new class($state, $calls) extends SemaphoreClient {
                /** @var array<int,string> */
                private array $state;
                /** @var list<int> */
                private array $calls;

                /** @param array<int,string> $state @param list<int> $calls */
                public function __construct(array &$state, array &$calls)
                {
                    $this->state = &$state;
                    $this->calls = &$calls;
                }

                public function get(string $path): array
                {
                    if (preg_match('#^project/\d+/tasks/(\d+)$#', $path, $m)) {
                        $tid = (int) $m[1];
                        $this->calls[] = $tid;

                        return ['id' => $tid, 'project_id' => 3, 'status' => $this->state[$tid] ?? 'running'];
                    }

                    return [];
                }
            };
            $svc = new PostRunValidationService($runs, $locks, new DeviceStateSnapshotService(), new TaskService($fakeClient));
            $logger = Facade::getFacadeApplication()->make('log');

            // Tick at t=0: Run A still running (untouched, warning logged once); legacy Run B re-checked and finalized!
            $svc->tick($now);
            self::assertContains(5091, $calls);
            self::assertContains(5092, $calls, 'Legacy-touched run (last_checked_at >24h after created_at) must still be re-checked');
            self::assertSame('submitted', $runs->findByTask(3, 5091)['status']);
            self::assertSame($uuidA, $lockMap[51] ?? null);
            self::assertSame('success', $runs->findByTask(3, 5092)['status']);

            $activeWarningsAfterT0 = array_values(array_filter(
                $logger->warnings,
                static fn (array $w): bool => str_contains($w['message'], 'still active in Semaphore')
            ));
            self::assertCount(1, $activeWarningsAfterT0);

            // Tick at t=+10m: Run A must NOT be re-queried yet (hourly interval)
            $calls = [];
            $svc->tick($now + 600);
            self::assertNotContains(5091, $calls, 'Expired still-running run must not be re-queried within 1h');

            // Tick at t=+2h: Run A finishes in Semaphore -> re-checked, finalized, lock released!
            $state[5091] = 'success';
            $calls = [];
            $svc->tick($now + 7200);
            self::assertContains(5091, $calls, 'Expired still-running run must be re-checked after 1h');
            self::assertSame('success', $runs->findByTask(3, 5091)['status']);
            self::assertArrayNotHasKey(51, $lockMap);
        }

        public function testFindExpiredOpenNonRolloutRunsOrdersByLastCheckedAtAscNullsFirst(): void
        {
            $now = time();
            $cutoff = date('Y-m-d H:i:s', $now - (24 * 3600));
            $runs = new RunRecordStore();

            // Create 12 expired runs (> MAX_SEMAPHORE_API_CALLS_PER_TICK = 10) with mixed last_checked_at
            // and intentionally newer created_at on recently checked rows to prove ordering uses last_checked_at ASC (NULLs first).
            $spec = [
                // [taskId, createdHoursAgo, lastCheckedHoursAgo (null = never)]
                [6101, 25, 1],   // newest created, recently checked -> should be LAST
                [6102, 26, 2],   // checked 2h ago
                [6103, 27, 5],   // checked 5h ago
                [6104, 28, 3],   // checked 3h ago
                [6105, 29, 8],   // checked 8h ago
                [6106, 30, null], // never checked -> NULLs first
                [6107, 31, 4],
                [6108, 32, 6],
                [6109, 33, 7],
                [6110, 34, 9],
                [6111, 35, 10],  // oldest non-null last_checked_at -> first after NULLs
                [6112, 36, null], // never checked -> NULLs first
            ];
            foreach ($spec as [$tid, $cAgo, $lcAgo]) {
                $rid = $runs->createPending(3, 7, 5, 'alice', [50], null, ['dry_run' => false]);
                $runs->markSubmitted($rid, $tid);
                DB::table(RunRecordStore::TABLE)->where('id', $rid)->update([
                    'created_at' => date('Y-m-d H:i:s', $now - ($cAgo * 3600)),
                    'last_checked_at' => $lcAgo === null ? null : date('Y-m-d H:i:s', $now - ($lcAgo * 3600)),
                ]);
            }

            $batch = $runs->findExpiredOpenNonRolloutRuns($cutoff, 10);
            self::assertCount(10, $batch);
            $ids = array_column($batch, 'task_id');
            // Expected order: NULLs first (6106, 6112 by id ASC), then oldest last_checked_at ASC (6111..6104),
            // leaving the two most-recently checked runs (6102 at 2h, 6101 at 1h) out of the 10-item cap.
            self::assertSame([6106, 6112, 6111, 6110, 6105, 6109, 6108, 6103, 6107, 6104], $ids);
        }

        public function testAlreadyUnreachableBeforeChangeTimesOutAsInconclusiveNotFailed(): void
        {
            $finishedTs = time();
            $staleTime = date('Y-m-d H:i:s', $finishedTs - 3600);

            DB::table('devices')->insert([
                'device_id' => 60,
                'hostname' => 'sw-already-down',
                'ip' => inet_pton('10.5.0.60'),
                'status' => 0,
                'disabled' => 0,
                'os' => 'aos7',
                'version' => '8.10.1',
                'last_polled' => $staleTime,
                'last_ping' => $staleTime,
            ]);

            $snapshots = new DeviceStateSnapshotService();
            $before = $snapshots->captureForDevices(Device::query()->whereIn('device_id', [60])->get());
            self::assertFalse($before[60]['snmp_reachable']);

            $runs = new RunRecordStore();
            $rid = $runs->createPending(3, 7, 5, 'alice', [60], null, ['dry_run' => false]);
            $runs->saveBeforeSnapshot($rid, $before);
            $runs->markSubmitted($rid, 6060);
            $runs->markTerminalStatus($rid, 'success', date('Y-m-d H:i:s', $finishedTs));
            $runs->markValidationPending($rid);

            $lockMap = [];
            $locks = new DeviceLockService(
                static fn (int $id, string $owner, int $ttl): bool => true,
                static function (int $id, string $owner): void {}
            );
            $svc = new PostRunValidationService($runs, $locks, $snapshots, null);

            $res = $svc->tick($finishedTs + (30 * 60));
            self::assertSame(1, $res['inconclusive']);
            self::assertSame(0, $res['validated']);

            $final = $runs->findByTask(3, 6060);
            self::assertSame(DeviceStateSnapshotService::OUTCOME_VALIDATION_INCONCLUSIVE, $final['validation_state']);
            self::assertSame('inconclusive', $final['validation_result']['verdict']);
            self::assertStringContainsString('already unreachable before the change', (string) $final['validation_result']['inconclusiveReason']);
            self::assertSame(['sw-already-down'], $final['validation_result']['alreadyUnreachableDevices']);
        }

        private function ensureSupportTables(): void
        {
            if (! Schema::hasTable('plugins')) {
                Schema::create('plugins', static function (Blueprint $table): void {
                    $table->increments('plugin_id');
                    $table->string('plugin_name', 128)->unique();
                    $table->integer('plugin_active')->default(1);
                    $table->text('settings')->nullable();
                });
            }
            if (! Schema::hasTable('ports')) {
                Schema::create('ports', static function (Blueprint $table): void {
                    $table->increments('port_id');
                    $table->unsignedBigInteger('device_id');
                    $table->string('ifName', 64)->nullable();
                    $table->string('ifOperStatus', 16)->default('up');
                    $table->string('ifAdminStatus', 16)->default('up');
                    $table->tinyInteger('deleted')->default(0);
                    $table->tinyInteger('ignore')->default(0);
                    $table->tinyInteger('disabled')->default(0);
                });
            }
            if (! Schema::hasTable('links')) {
                Schema::create('links', static function (Blueprint $table): void {
                    $table->increments('id');
                    $table->unsignedBigInteger('local_device_id');
                    $table->unsignedBigInteger('remote_device_id')->nullable();
                });
            }
            if (! Schema::hasTable('alerts')) {
                Schema::create('alerts', static function (Blueprint $table): void {
                    $table->increments('id');
                    $table->unsignedBigInteger('device_id');
                    $table->integer('state')->default(0);
                    $table->string('severity', 32)->default('warning');
                });
            }
            if (! Schema::hasTable('sensors')) {
                Schema::create('sensors', static function (Blueprint $table): void {
                    $table->increments('sensor_id');
                    $table->unsignedBigInteger('device_id');
                    $table->string('sensor_class', 32)->default('state');
                    $table->string('sensor_descr', 128)->default('');
                    $table->float('sensor_current')->default(0);
                    $table->tinyInteger('sensor_deleted')->default(0);
                });
            }
        }

        private function installAuthorizeGate(): void
        {
            $container = Facade::getFacadeApplication();
            $gate = new class {
                /** @var ?callable(object,string,mixed):bool */
                public $policy = null;

                public function authorize(string $ability, mixed $arguments = null): bool
                {
                    return true;
                }

                public function allows(string $ability, mixed $arguments = null): bool
                {
                    return true;
                }

                public function forUser(object $user): object
                {
                    $policy = $this->policy;

                    return new class($user, $policy) {
                        private object $user;
                        /** @var ?callable(object,string,mixed):bool */
                        private $policy;

                        public function __construct(object $user, ?callable $policy)
                        {
                            $this->user = $user;
                            $this->policy = $policy;
                        }

                        public function allows(string $ability, mixed $subject = null): bool
                        {
                            if ($this->policy !== null) {
                                return (bool) ($this->policy)($this->user, $ability, $subject);
                            }

                            return true;
                        }
                    };
                }
            };
            $container->instance(\Illuminate\Contracts\Auth\Access\Gate::class, $gate);
            $container->instance('gate', $gate);
            Facade::clearResolvedInstance('gate');
        }
    }
}
