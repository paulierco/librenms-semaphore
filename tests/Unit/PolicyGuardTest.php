<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest;
use LibreNMS\Plugins\Semaphore\DTO\PolicyContext;
use LibreNMS\Plugins\Semaphore\DTO\PolicyDecision;
use LibreNMS\Plugins\Semaphore\Services\DeviceLockService;
use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
use LibreNMS\Plugins\Semaphore\Services\ExecutionOrchestrator;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\PolicyGuard;
use LibreNMS\Plugins\Semaphore\Services\RolloutService;
use LibreNMS\Plugins\Semaphore\Services\RolloutStore;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;
use LibreNMS\Plugins\Semaphore\Services\TopologyPlannerService;
use PHPUnit\Framework\TestCase;

final class PolicyGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__semaphore_test_config'] = [
            'semaphore.url' => 'https://sem.example.test',
            'semaphore.project_id' => '3',
            'semaphore.allow_http' => false,
            'semaphore.read_only_mode' => false,
            'semaphore.rbac_enabled' => false,
            'semaphore.servicenow_require_ticket' => false,
            'semaphore.require_maintenance' => false,
            'semaphore.preflight_enforce' => false,
            'semaphore.oxidized_auto_backup' => false,
            'semaphore.lock_ttl_seconds' => 1800,
        ];
        SqliteTestHarness::bootAndMigrate();
    }

    public function testMigrationAddsReplayAndRolloutConfirmColumns(): void
    {
        self::assertTrue(Schema::hasColumn('semaphore_runs', 'survey_json'));
        self::assertTrue(Schema::hasColumn('semaphore_runs', 'tags'));
        self::assertTrue(Schema::hasColumn('semaphore_runs', 'skip_tags'));
        self::assertTrue(Schema::hasColumn('semaphore_runs', 'diff'));
        self::assertTrue(Schema::hasColumn('semaphore_rollouts', 'confirmed_by'));
        self::assertTrue(Schema::hasColumn('semaphore_rollouts', 'confirmed_at'));
    }

    public function testRetryPreservesOriginalSurveyTagsDiffAndEnforcesConfirmAndCompatibility(): void
    {
        $policyStore = new TemplatePolicyStore();
        $policyStore->upsert([
            'project_id' => 3,
            'template_id' => 21,
            'risk_level' => 'medium', // requires_confirm = true
            'supported_os' => ['aos7', 'aos8'],
            'supported_models' => [],
            'require_maintenance' => false,
            'require_backup' => false,
            'require_approval' => false,
            'max_parallel_hosts' => null,
        ]);

        DB::table('devices')->insert([
            'device_id' => 10,
            'hostname' => 'sw-aos8-1',
            'ip' => inet_pton('10.0.1.10'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos8',
            'version' => '8.10.1',
            'last_polled' => date('Y-m-d H:i:s'),
        ]);
        DB::table('devices')->insert([
            'device_id' => 11,
            'hostname' => 'sw-ios-bad',
            'ip' => inet_pton('10.0.1.11'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'ios',
            'version' => '17.3',
            'last_polled' => date('Y-m-d H:i:s'),
        ]);

        $fakeClient = $this->makeFakeClient();
        $tasks = new TaskService($fakeClient);
        $lockMap = [];
        $locks = new DeviceLockService($this->memLock($lockMap), $this->memUnlock($lockMap));
        $runs = new RunRecordStore();
        $orchestrator = new ExecutionOrchestrator(
            $tasks,
            new MaintenanceService(),
            $runs,
            $locks,
            new DeviceStateSnapshotService(),
            null,
            null,
            $policyStore,
        );

        // 1. Original run persists survey {vlan_id: 230}, tags, skip_tags, diff
        $orig = $orchestrator->execute(new ExecutionRequest(
            projectId: 3,
            template: [
                'id' => 21,
                'name' => 'Assign VLAN',
                'surveyVars' => [['name' => 'vlan_id', 'title' => 'VLAN ID', 'type' => 'int', 'required' => true, 'values' => []]],
            ],
            targets: ['sw-aos8-1'],
            allDeviceIds: [10],
            uncoveredIds: [10],
            maintenanceMinutes: 0,
            userId: 5,
            username: 'alice',
            diff: true,
            tags: 'vlan',
            skipTags: 'backup',
            survey: ['vlan_id' => 230],
            operation: PolicyContext::OP_RUN,
            confirmText: 'sw-aos8-1',
            confirmExpected: 'sw-aos8-1',
        ));
        self::assertNull($orig['errorResponse'], $orig['errorResponse'] ? (string) $orig['errorResponse']->getContent() : '');
        $origRun = $runs->findByTask(3, (int) $orig['task']['id']);
        self::assertNotNull($origRun);
        self::assertSame(['vlan_id' => 230], $origRun['survey']);
        self::assertSame('vlan', $origRun['tags']);
        self::assertSame('backup', $origRun['skip_tags']);
        self::assertTrue($origRun['diff']);
        $lockMap = [];

        // 2. Retry with no confirmText -> 422 confirm_mismatch (and NO lock taken)
        $noConfirm = $orchestrator->execute(new ExecutionRequest(
            projectId: 3,
            template: [
                'id' => 21,
                'name' => 'Assign VLAN',
                'surveyVars' => [['name' => 'vlan_id', 'title' => 'VLAN ID', 'type' => 'int', 'required' => true, 'values' => []]],
            ],
            targets: ['sw-aos8-1'],
            allDeviceIds: [10],
            uncoveredIds: [10],
            maintenanceMinutes: 0,
            userId: 5,
            username: 'alice',
            diff: (bool) $origRun['diff'],
            tags: $origRun['tags'],
            skipTags: $origRun['skip_tags'],
            survey: $origRun['survey'],
            operation: PolicyContext::OP_RETRY,
            confirmText: '',
            confirmExpected: 'CONFIRM',
        ));
        self::assertNotNull($noConfirm['errorResponse']);
        self::assertSame(422, $noConfirm['errorResponse']->getStatusCode());
        self::assertSame(PolicyDecision::CODE_CONFIRM_MISMATCH, $noConfirm['errorResponse']->getData(true)['error_code']);
        self::assertSame([], $lockMap);

        // 3. Retry against incompatible OS device -> 422 compat_os_mismatch
        $badOs = $orchestrator->execute(new ExecutionRequest(
            projectId: 3,
            template: [
                'id' => 21,
                'name' => 'Assign VLAN',
                'surveyVars' => [['name' => 'vlan_id', 'title' => 'VLAN ID', 'type' => 'int', 'required' => true, 'values' => []]],
            ],
            targets: ['sw-ios-bad'],
            allDeviceIds: [11],
            uncoveredIds: [11],
            maintenanceMinutes: 0,
            userId: 5,
            username: 'alice',
            survey: $origRun['survey'],
            operation: PolicyContext::OP_RETRY,
            confirmText: 'CONFIRM',
            confirmExpected: 'CONFIRM',
        ));
        self::assertNotNull($badOs['errorResponse']);
        self::assertSame(422, $badOs['errorResponse']->getStatusCode());
        self::assertSame(PolicyDecision::CODE_COMPAT_OS_MISMATCH, $badOs['errorResponse']->getData(true)['error_code']);

        // 4. Retry with CONFIRM on compatible device submits vlan_id=230
        $retryOk = $orchestrator->execute(new ExecutionRequest(
            projectId: 3,
            template: [
                'id' => 21,
                'name' => 'Assign VLAN',
                'surveyVars' => [['name' => 'vlan_id', 'title' => 'VLAN ID', 'type' => 'int', 'required' => true, 'values' => []]],
            ],
            targets: ['sw-aos8-1'],
            allDeviceIds: [10],
            uncoveredIds: [10],
            maintenanceMinutes: 0,
            userId: 5,
            username: 'alice',
            diff: (bool) $origRun['diff'],
            tags: $origRun['tags'],
            skipTags: $origRun['skip_tags'],
            survey: $origRun['survey'],
            operation: PolicyContext::OP_RETRY,
            confirmText: 'CONFIRM',
            confirmExpected: 'CONFIRM',
        ));
        self::assertNull($retryOk['errorResponse'], $retryOk['errorResponse'] ? (string) $retryOk['errorResponse']->getContent() : '');
        $lastPayload = end($fakeClient->payloads);
        self::assertSame('{"vlan_id":230}', $lastPayload['environment'] ?? '');
        self::assertSame('vlan', $lastPayload['tags'] ?? '');
        self::assertSame('backup', $lastPayload['skip_tags'] ?? '');
        self::assertTrue($lastPayload['diff'] ?? false);
    }

    public function testSecretSurveyFieldStoresMarkerInsteadOfPlaintext(): void
    {
        $stored = ExecutionOrchestrator::sanitizeSurveyForStorage(
            [
                ['name' => 'vlan_id', 'type' => 'int'],
                ['name' => 'api_secret', 'type' => 'secret'],
            ],
            ['vlan_id' => 230, 'api_secret' => 'super-secret-value']
        );
        self::assertSame(['__has_secret' => true], $stored);
        self::assertStringNotContainsString('super-secret-value', (string) json_encode($stored));
    }

    public function testRolloutCreationEnforcesMaintenanceMaxParallelConfirmAndRollbackCompatibility(): void
    {
        $policyStore = new TemplatePolicyStore();
        $policyStore->upsert([
            'project_id' => 3,
            'template_id' => 30,
            'risk_level' => 'high',
            'supported_os' => ['aos8'],
            'supported_models' => [],
            'require_maintenance' => true,
            'require_backup' => false,
            'require_approval' => false,
            'max_parallel_hosts' => 1,
        ]);
        $policyStore->upsert([
            'project_id' => 3,
            'template_id' => 31, // rollback template only supports ios!
            'risk_level' => 'high',
            'supported_os' => ['ios'],
            'supported_models' => [],
            'require_maintenance' => false,
            'require_backup' => false,
            'require_approval' => false,
            'max_parallel_hosts' => null,
        ]);

        DB::table('devices')->insert([
            ['device_id' => 101, 'hostname' => 'sw-1', 'ip' => inet_pton('10.0.2.1'), 'status' => 1, 'disabled' => 0, 'os' => 'aos8', 'version' => '8.10.1', 'last_polled' => date('Y-m-d H:i:s')],
            ['device_id' => 102, 'hostname' => 'sw-2', 'ip' => inet_pton('10.0.2.2'), 'status' => 1, 'disabled' => 0, 'os' => 'aos8', 'version' => '8.10.1', 'last_polled' => date('Y-m-d H:i:s')],
        ]);

        $devices = [
            ['device_id' => 101, 'hostname' => 'sw-1', 'target' => 'sw-1', 'os' => 'aos8', 'hardware' => 'OS6860'],
            ['device_id' => 102, 'hostname' => 'sw-2', 'target' => 'sw-2', 'os' => 'aos8', 'hardware' => 'OS6860'],
        ];

        $fakeClient = $this->makeFakeClient();
        $tasks = new TaskService($fakeClient);
        $lockMap = [];
        $locks = new DeviceLockService($this->memLock($lockMap), $this->memUnlock($lockMap));
        $runs = new RunRecordStore();
        $orchestrator = new ExecutionOrchestrator($tasks, new MaintenanceService(), $runs, $locks, new DeviceStateSnapshotService(), null, null, $policyStore);
        $rolloutSvc = new RolloutService(
            new RolloutStore(),
            $tasks,
            $orchestrator,
            $runs,
            new DeviceStateSnapshotService(),
            new class extends TopologyPlannerService {
                public function loadTopologyEdges(array $deviceIds): array { return []; }
            },
            null,
            $policyStore,
        );

        // 1. Rollout with require_maintenance and 0 minutes -> refused
        try {
            $rolloutSvc->create(3, 30, 'AOS8 Upgrade', 'Maint Rollout', 5, 'alice', $devices, [
                'canary_size' => 1,
                'wave_sizes' => '1',
                'maintenance_minutes' => 0,
                'confirm_text' => 'Maint Rollout',
            ]);
            self::fail('Expected require_maintenance rollout with 0 minutes to fail');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Maintenance required', $e->getMessage());
        }

        // 2. Rollout with wave size 2 > max_parallel_hosts 1 -> refused
        try {
            $rolloutSvc->create(3, 30, 'AOS8 Upgrade', 'Too Wide', 5, 'alice', $devices, [
                'canary_size' => 0,
                'wave_sizes' => '2',
                'maintenance_minutes' => 30,
                'confirm_text' => 'Too Wide',
            ]);
            self::fail('Expected wave size exceeding max_parallel_hosts to fail');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('max_parallel_hosts', $e->getMessage());
        }

        // 3. Rollout with incompatible rollback template -> refused
        try {
            $rolloutSvc->create(3, 30, 'AOS8 Upgrade', 'Bad Rollback', 5, 'alice', $devices, [
                'canary_size' => 1,
                'wave_sizes' => '1',
                'maintenance_minutes' => 30,
                'rollback_template_id' => 31,
                'confirm_text' => 'Bad Rollback',
            ]);
            self::fail('Expected incompatible rollback template to fail');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Rollback template', $e->getMessage());
            self::assertStringContainsString('aos8', $e->getMessage());
        }

        // 4. Mid-rollout policy tightening: create permissive rollout (0m maint), tighten policy to require_maintenance=true, then advance()
        $policyStore->upsert([
            'project_id' => 3,
            'template_id' => 30,
            'risk_level' => 'high',
            'supported_os' => ['aos8'],
            'supported_models' => [],
            'require_maintenance' => false,
            'require_backup' => false,
            'require_approval' => false,
            'max_parallel_hosts' => 1,
        ]);
        $created = $rolloutSvc->create(3, 30, 'AOS8 Upgrade', 'Tightened Mid-Rollout', 5, 'alice', $devices, [
            'canary_size' => 1,
            'wave_sizes' => '1',
            'maintenance_minutes' => 0,
            'confirm_text' => 'Tightened Mid-Rollout',
        ]);
        self::assertSame('alice', $created['confirmed_by']);
        self::assertNotNull($created['confirmed_at']);

        // Tighten policy mid-rollout!
        $policyStore->upsert([
            'project_id' => 3,
            'template_id' => 30,
            'risk_level' => 'high',
            'supported_os' => ['aos8'],
            'supported_models' => [],
            'require_maintenance' => true,
            'require_backup' => false,
            'require_approval' => false,
            'max_parallel_hosts' => 1,
        ]);

        $paused = $rolloutSvc->advance((int) $created['id'], 'alice');
        self::assertSame('paused', $paused['status']);
        self::assertSame('pending', $paused['waves'][0]['status']);
        self::assertSame(PolicyDecision::CODE_MAINTENANCE_REQUIRED, $paused['waves'][0]['error_code'] ?? null);
        self::assertStringContainsString('Maintenance required', (string) ($paused['pause_reason'] ?? ''));
    }

    private function makeFakeClient(): SemaphoreClient
    {
        return new class extends SemaphoreClient {
            /** @var list<array<string,mixed>> */
            public array $payloads = [];
            private int $nextId = 2001;

            public function get(string $path): array
            {
                if (str_ends_with($path, '/templates')) {
                    return [
                        [
                            'id' => 21,
                            'name' => 'Assign VLAN',
                            'task_params' => ['allow_override_limit' => true],
                            'survey_vars' => [['name' => 'vlan_id', 'title' => 'VLAN ID', 'type' => 'int', 'required' => true]],
                        ],
                        [
                            'id' => 30,
                            'name' => 'AOS8 Upgrade',
                            'task_params' => ['allow_override_limit' => true],
                        ],
                        [
                            'id' => 31,
                            'name' => 'IOS Rollback',
                            'task_params' => ['allow_override_limit' => true],
                        ],
                    ];
                }

                return [];
            }

            public function post(string $path, array $payload = []): array
            {
                $this->payloads[] = $payload;

                return [
                    'id' => $this->nextId++,
                    'template_id' => (int) ($payload['template_id'] ?? 0),
                    'project_id' => 3,
                    'status' => 'running',
                    'limit' => (string) ($payload['limit'] ?? ''),
                ];
            }
        };
    }

    public function testRolloutStoreRejectsSpoofedConfirmationAndRollbackMetaFields(): void
    {
        $GLOBALS['__semaphore_test_config']['semaphore.token'] = 'test-token';
        if (! function_exists('abort_unless')) {
            eval('function abort_unless(bool $b, int $code = 404, string $msg = ""): void { if (! $b) throw new \RuntimeException("HTTP {$code}: {$msg}"); }');
        }
        $gate = new class {
            public function authorize(string $ability, mixed $subject = null): bool
            {
                return true;
            }

            public function allows(string $ability, mixed $subject = null): bool
            {
                return true;
            }

            public function forUser(object $user): object
            {
                return new class {
                    public function allows(string $ability, mixed $subject = null): bool
                    {
                        return true;
                    }
                };
            }
        };
        $container = \Illuminate\Support\Facades\Facade::getFacadeApplication();
        $container->instance(\Illuminate\Contracts\Auth\Access\Gate::class, $gate);
        $container->instance('gate', $gate);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('gate');

        if (! Schema::hasTable('locations')) {
            Schema::create('locations', static function (\Illuminate\Database\Schema\Blueprint $table): void {
                $table->increments('id');
                $table->string('location', 128)->default('');
            });
        }
        if (! Schema::hasColumn('devices', 'hardware')) {
            Schema::table('devices', static function (\Illuminate\Database\Schema\Blueprint $table): void {
                $table->string('hardware', 128)->nullable();
            });
        }
        if (! Schema::hasColumn('devices', 'location_id')) {
            Schema::table('devices', static function (\Illuminate\Database\Schema\Blueprint $table): void {
                $table->unsignedInteger('location_id')->nullable();
            });
        }

        DB::table('devices')->insert([
            'device_id' => 70,
            'hostname' => 'sw-rollout-spoof',
            'ip' => inet_pton('10.9.0.70'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos8',
            'version' => '8.10.1',
        ]);

        $policyStore = new TemplatePolicyStore();
        $policyStore->upsert([
            'project_id' => 3,
            'template_id' => 30,
            'risk_level' => 'high', // requires_confirm = true
            'supported_os' => ['aos8'],
            'supported_models' => [],
            'require_maintenance' => false,
            'require_backup' => false,
            'require_approval' => false,
            'max_parallel_hosts' => null,
        ]);

        $fakeClient = $this->makeFakeClient();
        $tasks = new TaskService($fakeClient);
        $runs = new RunRecordStore();
        $locks = new DeviceLockService();
        $rolloutStore = new RolloutStore();
        $rolloutService = new RolloutService(
            $rolloutStore,
            $tasks,
            new ExecutionOrchestrator($tasks, new MaintenanceService(), $runs, $locks, new DeviceStateSnapshotService(), null, null, $policyStore),
            $runs,
            new DeviceStateSnapshotService(),
            new TopologyPlannerService(),
            null,
            $policyStore,
        );

        $req = \Illuminate\Http\Request::create('/plugin/semaphore/rollouts', 'POST', [
            'project_id' => 3,
            'template_id' => 30,
            'name' => 'Prod AOS8 Rollout',
            'selected_device_ids' => [70],
            'device_ids' => [70],
            'confirmed_by' => 'spoofed-admin',
            'confirmed_at' => '2027-01-01 00:00:00',
            'confirm_expected' => 'SPOOF',
            'rollback_template_meta' => ['id' => 31, 'name' => 'Fake RB', 'surveyVars' => []],
            // intentionally missing valid confirm_text!
        ]);
        $req->setUserResolver(static fn () => (object) ['user_id' => 5, 'username' => 'alice', 'level' => 10]);

        $controller = new \LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreRolloutController();
        $res = $controller->store($req, $tasks, $rolloutService, $policyStore);
        self::assertSame(422, $res->getStatusCode(), 'Spoofed confirmed_by/confirmed_at/confirm_expected must NOT bypass typed confirmation');
        self::assertStringContainsString('Confirmation', (string) $res->getContent());
        self::assertSame(0, DB::table(RolloutStore::TABLE)->count());
    }

    public function testExecutionOrchestratorFailsClosed503WhenDeviceMetadataMissingOrThrows(): void
    {
        DB::table('devices')->insert([
            'device_id' => 10,
            'hostname' => 'sw-present',
            'ip' => inet_pton('10.0.2.10'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos8',
            'version' => '8.10.1',
        ]);

        $policyStore = new TemplatePolicyStore();
        $lockMap = [];
        $locks = new DeviceLockService($this->memLock($lockMap), $this->memUnlock($lockMap));
        $orchestrator = new ExecutionOrchestrator(
            new TaskService($this->makeFakeClient()),
            new MaintenanceService(),
            new RunRecordStore(),
            $locks,
            new DeviceStateSnapshotService(),
            null,
            null,
            $policyStore,
        );

        // Case 1: fewer devices loaded than requested (device 999 missing) -> 503 device_metadata_unavailable, no locks
        $partial = $orchestrator->execute(new ExecutionRequest(
            projectId: 3,
            template: ['id' => 21, 'name' => 'Read Only Check'],
            targets: ['sw-present', 'sw-missing'],
            allDeviceIds: [10, 999],
            uncoveredIds: [],
            maintenanceMinutes: 0,
            userId: 5,
            username: 'alice',
        ));
        self::assertNotNull($partial['errorResponse']);
        self::assertSame(503, $partial['errorResponse']->getStatusCode());
        self::assertSame('device_metadata_unavailable', $partial['errorResponse']->getData(true)['error_code']);
        self::assertSame([], $lockMap);

        // Case 2: device query throws (drop devices table) -> 503 device_metadata_unavailable, no locks
        Schema::drop('devices');
        $thrown = $orchestrator->execute(new ExecutionRequest(
            projectId: 3,
            template: ['id' => 21, 'name' => 'Read Only Check'],
            targets: ['sw-present'],
            allDeviceIds: [10],
            uncoveredIds: [],
            maintenanceMinutes: 0,
            userId: 5,
            username: 'alice',
        ));
        self::assertNotNull($thrown['errorResponse']);
        self::assertSame(503, $thrown['errorResponse']->getStatusCode());
        self::assertSame('device_metadata_unavailable', $thrown['errorResponse']->getData(true)['error_code']);
        self::assertSame([], $lockMap);
    }

    /** @param array<int,string> $map */
    private function memLock(array &$map): callable
    {
        return static function (int $id, string $owner) use (&$map): bool {
            if (isset($map[$id])) {
                return false;
            }
            $map[$id] = $owner;

            return true;
        };
    }

    /** @param array<int,string> $map */
    private function memUnlock(array &$map): callable
    {
        return static function (int $id, string $owner) use (&$map): void {
            if (($map[$id] ?? null) === $owner) {
                unset($map[$id]);
            }
        };
    }
}
