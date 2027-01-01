<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest;
use LibreNMS\Plugins\Semaphore\Exceptions\LimitMismatchException;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\DeviceLockService;
use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
use LibreNMS\Plugins\Semaphore\Services\ExecutionOrchestrator;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\PreflightService;
use LibreNMS\Plugins\Semaphore\Services\RolloutService;
use LibreNMS\Plugins\Semaphore\Services\RolloutStore;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;
use LibreNMS\Plugins\Semaphore\Services\TopologyPlannerService;
use PHPUnit\Framework\TestCase;

final class ApprovalAndRolloutFlowTest extends TestCase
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
            'semaphore.servicenow_ticket_regex' => '/\ACHG[0-9]{6,10}\z/i',
            'semaphore.preflight_enforce' => false,
            'semaphore.oxidized_auto_backup' => false,
            'semaphore.approval_ttl_hours' => 24,
            'semaphore.rollout_approval_ttl_hours' => 168,
            'semaphore.lock_ttl_seconds' => 1800,
        ];
        SqliteTestHarness::bootAndMigrate();
    }

    public function testAllMigrationsCreateExpectedSchema(): void
    {
        self::assertTrue(Schema::hasTable('semaphore_runs'));
        self::assertTrue(Schema::hasTable('semaphore_approvals'));
        self::assertTrue(Schema::hasTable('semaphore_rollouts'));
        self::assertTrue(Schema::hasTable('semaphore_template_policies'));
        self::assertTrue(Schema::hasTable('semaphore_device_locks'));

        self::assertTrue(Schema::hasColumn('semaphore_approvals', 'params_hash'));
        self::assertTrue(Schema::hasColumn('semaphore_approvals', 'expires_at'));
        self::assertTrue(Schema::hasColumn('semaphore_approvals', 'approval_type'));
        self::assertTrue(Schema::hasColumn('semaphore_approvals', 'plan_hash'));
        self::assertTrue(Schema::hasColumn('semaphore_approvals', 'rollout_id'));

        self::assertTrue(Schema::hasColumn('semaphore_rollouts', 'approval_id'));
        self::assertTrue(Schema::hasColumn('semaphore_rollouts', 'change_ticket'));
        self::assertTrue(Schema::hasColumn('semaphore_rollouts', 'plan_hash'));
    }

    public function testCriticalPolicyOverridesSpoofedRiskAndRejectsUnauthorizedDevices(): void
    {
        $policyStore = new TemplatePolicyStore();
        $policyStore->upsert([
            'project_id' => 3,
            'template_id' => 7,
            'risk_level' => 'critical',
            'supported_os' => [],
            'supported_models' => [],
            'require_maintenance' => false,
            'require_backup' => false,
            'require_approval' => true,
            'max_parallel_hosts' => null,
        ]);

        $resolved = TemplatePolicyService::resolveEffectivePolicy(7, 'Core Upgrade', $policyStore->findForTemplate(3, 7));
        self::assertSame('critical', $resolved['risk_level']);
        self::assertSame(2, $resolved['required_approvals']);

        // Unauthorized device ID 99 must be rejected with clear error, not silently dropped
        try {
            ChangeApprovalService::resolveRequestMetadata($resolved, [10, 20, 99], [10, 20], 'CHG0012345');
            self::fail('Expected unauthorized device ID 99 to throw');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('99', $e->getMessage());
        }

        // Invalid change ticket format must be rejected
        try {
            ChangeApprovalService::resolveRequestMetadata($resolved, [10, 20], [10, 20], 'INVALID_TICKET');
            self::fail('Expected invalid change_ticket to throw');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Invalid change ticket format', $e->getMessage());
        }

        // Valid request ignores requester's low risk and requires 2 approvals
        $meta = ChangeApprovalService::resolveRequestMetadata($resolved, [10, 20], [10, 20], 'chg0012345');
        self::assertSame('critical', $meta['risk_level']);
        self::assertSame(2, $meta['required_approvals']);
        self::assertSame('CHG0012345', $meta['change_ticket']);

        // Direct createRequest with invalid risk string is rejected
        $approvals = new ChangeApprovalService();
        try {
            $approvals->createRequest([
                'project_id' => 3,
                'template_id' => 7,
                'risk_level' => 'super_custom_bad',
                'requester_user_id' => 5,
                'payload' => ['device_ids' => [10]],
            ]);
            self::fail('Expected invalid risk_level to throw');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Risk level must be one of', $e->getMessage());
        }
    }

    public function testEndToEndSingleApprovalFlowApproveExecuteAndBlockReplayOrTampering(): void
    {
        $policyStore = new TemplatePolicyStore();
        $policyStore->upsert([
            'project_id' => 3,
            'template_id' => 7,
            'risk_level' => 'critical',
            'supported_os' => [],
            'supported_models' => [],
            'require_maintenance' => false,
            'require_backup' => false,
            'require_approval' => true,
            'max_parallel_hosts' => null,
        ]);

        $approvals = new ChangeApprovalService();
        $policy = TemplatePolicyService::resolveEffectivePolicy(7, 'Core Upgrade', $policyStore->findForTemplate(3, 7));
        $meta = ChangeApprovalService::resolveRequestMetadata($policy, [10, 20], [10, 20], 'CHG0012345');

        // 1. Requester #5 creates approval (even if requester tried sending required_approvals=1, critical forces 2)
        $created = $approvals->createRequest([
            'project_id' => 3,
            'template_id' => 7,
            'template_name' => 'Core Upgrade',
            'risk_level' => $meta['risk_level'],
            'required_approvals' => 1, // attempt downgrade -> must stay 2
            'change_ticket' => $meta['change_ticket'],
            'requester_user_id' => 5,
            'requester_username' => 'alice',
            'payload' => [
                'device_ids' => [10, 20],
                'prepared_params' => [
                    'dry_run' => false,
                    'diff' => false,
                    'tags' => 'upgrade',
                    'skip_tags' => '',
                    'git_branch' => 'main',
                    'survey' => ['vlan' => ' 20 ', 'optional_empty' => ''],
                ],
            ],
        ]);
        self::assertSame(2, $created['required_approvals']);
        self::assertSame('pending', $created['status']);

        // 2. Self-approval blocked
        try {
            $approvals->approve((int) $created['id'], 5, 'alice');
            self::fail('Self-approval should be blocked');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        // 3. First approver (#6) leaves status pending (1/2)
        $afterOne = $approvals->approve((int) $created['id'], 6, 'bob');
        self::assertSame('pending', $afterOne['status']);

        // 4. Second approver (#7) approves (2/2 -> approved)
        $afterTwo = $approvals->approve((int) $created['id'], 7, 'carol');
        self::assertSame('approved', $afterTwo['status']);

        // Build real ExecutionOrchestrator with real TaskService(fakeClient) + real MaintenanceService + in-memory Locks
        $fakeClient = $this->makeFakeSemaphoreClient();
        $realTasks = new TaskService($fakeClient);
        $lockMap = [];
        $locks = new DeviceLockService($this->makeMemoryLockBackend($lockMap), $this->makeMemoryUnlockBackend($lockMap));
        $runs = new RunRecordStore();
        $orchestrator = new ExecutionOrchestrator(
            $realTasks,
            new MaintenanceService(),
            $runs,
            $locks,
            new DeviceStateSnapshotService(),
            $approvals,
            null,
            $policyStore,
        );

        // Seed target devices 10 and 20 so PolicyGuard fails closed accurately with real device metadata
        DB::table('devices')->insert([
            ['device_id' => 10, 'hostname' => 'sw1.example', 'ip' => inet_pton('10.0.0.10'), 'status' => 1, 'disabled' => 0, 'os' => 'aos8', 'version' => '8.10.1'],
            ['device_id' => 20, 'hostname' => 'sw2.example', 'ip' => inet_pton('10.0.0.20'), 'status' => 1, 'disabled' => 0, 'os' => 'aos8', 'version' => '8.10.1'],
        ]);

        // 5. Tampered git_branch is REJECTED (403) and does not trigger Semaphore
        $tampered = $orchestrator->execute(new ExecutionRequest(
            projectId: 3,
            template: ['id' => 7, 'name' => 'Core Upgrade'],
            targets: ['sw1.example', 'sw2.example'],
            allDeviceIds: [10, 20],
            uncoveredIds: [10, 20],
            maintenanceMinutes: 0,
            userId: 5,
            username: 'alice',
            tags: 'upgrade',
            gitBranch: 'evil-unreviewed-branch',
            survey: ['vlan' => 20],
            approvalId: (int) $created['id'],
        ));
        self::assertNotNull($tampered['errorResponse']);
        self::assertSame(403, $tampered['errorResponse']->getStatusCode());
        self::assertCount(0, $fakeClient->triggered);

        // 6. Matching normalized execution (reordered device IDs, int survey value) SUCCEEDS
        $ok = $orchestrator->execute(new ExecutionRequest(
            projectId: 3,
            template: ['id' => 7, 'name' => 'Core Upgrade'],
            targets: ['sw2.example', 'sw1.example'],
            allDeviceIds: [20, 10],
            uncoveredIds: [20, 10],
            maintenanceMinutes: 0,
            userId: 5,
            username: 'alice',
            tags: 'upgrade',
            gitBranch: 'main',
            survey: ['vlan' => 20],
            approvalId: (int) $created['id'],
            confirmText: 'CONFIRM',
            confirmExpected: 'CONFIRM',
        ));
        self::assertNull($ok['errorResponse'], $ok['errorResponse'] ? (string) $ok['errorResponse']->getContent() : '');
        self::assertSame(1001, $ok['task']['id']);
        self::assertSame('executed', $approvals->find((int) $created['id'])['status']);

        // 7. Replaying the same approval ID is REJECTED (403)
        $lockMap = []; // clear locks to test approval replay specifically
        $replay = $orchestrator->execute(new ExecutionRequest(
            projectId: 3,
            template: ['id' => 7, 'name' => 'Core Upgrade'],
            targets: ['sw1.example', 'sw2.example'],
            allDeviceIds: [10, 20],
            uncoveredIds: [10, 20],
            maintenanceMinutes: 0,
            userId: 5,
            username: 'alice',
            tags: 'upgrade',
            gitBranch: 'main',
            survey: ['vlan' => 20],
            approvalId: (int) $created['id'],
        ));
        self::assertNotNull($replay['errorResponse']);
        self::assertSame(403, $replay['errorResponse']->getStatusCode());
        self::assertCount(1, $fakeClient->triggered);
    }

    public function testEndToEndThreeWaveRolloutWithPlanHashBoundApprovalAndNoReplay(): void
    {
        $policyStore = new TemplatePolicyStore();
        $policyStore->upsert([
            'project_id' => 3,
            'template_id' => 12,
            'risk_level' => 'high',
            'supported_os' => [],
            'supported_models' => [],
            'require_maintenance' => false,
            'require_backup' => false,
            'require_approval' => true,
            'max_parallel_hosts' => null,
        ]);

        $approvals = new ChangeApprovalService();
        $rolloutStore = new RolloutStore();
        $runs = new RunRecordStore();
        $fakeClient = $this->makeFakeSemaphoreClient();
        $realTasks = new TaskService($fakeClient);
        $lockMap = [];
        $locks = new DeviceLockService($this->makeMemoryLockBackend($lockMap), $this->makeMemoryUnlockBackend($lockMap));

        $orchestrator = new ExecutionOrchestrator(
            $realTasks,
            new MaintenanceService(),
            $runs,
            $locks,
            new DeviceStateSnapshotService(),
            $approvals,
            null,
            $policyStore,
        );

        $rolloutSvc = new RolloutService(
            $rolloutStore,
            $realTasks,
            $orchestrator,
            $runs,
            new DeviceStateSnapshotService(),
            $this->makeNoopTopology(),
            $approvals,
            $policyStore,
        );

        $devices = [
            ['device_id' => 101, 'hostname' => 'sw-acc-1', 'target' => 'sw-acc-1', 'location' => 'SiteA'],
            ['device_id' => 102, 'hostname' => 'sw-acc-2', 'target' => 'sw-acc-2', 'location' => 'SiteB'],
            ['device_id' => 103, 'hostname' => 'sw-acc-3', 'target' => 'sw-acc-3', 'location' => 'SiteC'],
        ];
        $beforePoll = gmdate('Y-m-d H:i:s', time() - 30);
        foreach ($devices as $idx => $d) {
            DB::table('devices')->insert([
                'device_id' => $d['device_id'],
                'hostname' => $d['hostname'],
                'ip' => inet_pton('10.0.0.'.(11 + $idx)),
                'status' => 1,
                'disabled' => 0,
                'os' => 'aos8',
                'version' => '8.10.1',
                'last_polled' => $beforePoll,
            ]);
        }
        $opts = [
            'canary_size' => 1,
            'wave_sizes' => '1,1',
            'soak_minutes' => 0,
            'manual_approval' => false,
            'maintenance_minutes' => 0,
            'dry_run' => false,
            'change_ticket' => 'CHG0099999',
            'confirm_text' => '3-Wave Upgrade',
        ];

        // 1. Preview plan and compute exact plan_hash (3 waves: [101], [102], [103])
        $previewPlan = TopologyPlannerService::buildPlan($devices, [], [
            'canary_size' => 1,
            'wave_sizes' => [1, 1],
            'max_per_site' => 0,
            'leaf_first' => true,
            'protect_redundant_pairs' => true,
        ]);
        self::assertCount(3, $previewPlan['waves']);
        $planHash = RolloutService::computePlanHash(3, 12, null, $previewPlan['waves'], $opts);

        // 2. Creating rollout without approval fails closed
        try {
            $rolloutSvc->create(3, 12, 'Firmware Rollout', '3-Wave Upgrade', 5, 'alice', $devices, $opts);
            self::fail('Rollout without approval should fail');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('approval', strtolower($e->getMessage()));
        }

        // 3. Single-use approval CANNOT be used as a rollout approval
        $singleAppr = $approvals->createRequest([
            'project_id' => 3,
            'template_id' => 12,
            'risk_level' => 'high',
            'approval_type' => 'single',
            'requester_user_id' => 5,
            'requester_username' => 'alice',
            'payload' => ['device_ids' => [101, 102, 103]],
        ]);
        $approvals->approve((int) $singleAppr['id'], 6, 'bob');
        try {
            $rolloutSvc->create(3, 12, 'Firmware Rollout', '3-Wave Upgrade', 5, 'alice', $devices, $opts + ['approval_id' => $singleAppr['id']]);
            self::fail('Single approval must not work for rollout');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('not a rollout approval', $e->getMessage());
        }

        // 4. Create genuine rollout approval bound to plan_hash, then approve it
        $rolloutAppr = $approvals->createRequest([
            'project_id' => 3,
            'template_id' => 12,
            'risk_level' => 'high',
            'approval_type' => 'rollout',
            'plan_hash' => $planHash,
            'change_ticket' => 'CHG0099999',
            'requester_user_id' => 5,
            'requester_username' => 'alice',
            'payload' => ['device_ids' => [101, 102, 103]],
        ]);
        $approvals->approve((int) $rolloutAppr['id'], 6, 'bob');

        // 5. Creating a rollout with altered config (different plan_hash) is REJECTED
        try {
            $rolloutSvc->create(3, 12, 'Firmware Rollout', 'Tampered Rollout', 5, 'alice', $devices, array_merge($opts, ['soak_minutes' => 30, 'approval_id' => $rolloutAppr['id'], 'confirm_text' => 'Tampered Rollout']));
            self::fail('Altered plan_hash must be rejected');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('plan_hash', $e->getMessage());
        }

        // 6. Create the real 3-wave rollout -> atomically claims approval to status='in_use' bound to rollout_id
        $rollout = $rolloutSvc->create(3, 12, 'Firmware Rollout', '3-Wave Upgrade', 5, 'alice', $devices, $opts + ['approval_id' => $rolloutAppr['id']]);
        self::assertSame((int) $rolloutAppr['id'], $rollout['approval_id']);
        self::assertSame('CHG0099999', $rollout['change_ticket']);
        self::assertSame($planHash, $rollout['plan_hash']);

        $claimedRec = $approvals->find((int) $rolloutAppr['id']);
        self::assertSame('in_use', $claimedRec['status']);
        self::assertSame((int) $rollout['id'], $claimedRec['rollout_id']);

        // 7. Replaying that approval on a SECOND rollout is REJECTED
        try {
            $rolloutSvc->create(3, 12, 'Firmware Rollout', 'Replay Rollout', 5, 'alice', $devices, array_merge($opts, ['approval_id' => $rolloutAppr['id'], 'confirm_text' => 'Replay Rollout']));
            self::fail('Replaying claimed rollout approval must be rejected');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('in_use', $e->getMessage());
        }

        // 8. Replaying that rollout approval on a normal single run is REJECTED
        $singleReplay = $orchestrator->execute(new ExecutionRequest(
            projectId: 3,
            template: ['id' => 12, 'name' => 'Firmware Rollout'],
            targets: ['sw-acc-1'],
            allDeviceIds: [101],
            uncoveredIds: [101],
            maintenanceMinutes: 0,
            userId: 5,
            username: 'alice',
            approvalId: (int) $rolloutAppr['id'],
        ));
        self::assertNotNull($singleReplay['errorResponse']);
        self::assertSame(403, $singleReplay['errorResponse']->getStatusCode());

        // 9. Advance through all 3 waves end-to-end (launch -> simulate fresh LibreNMS poll -> poll success -> next wave -> completed)
        $rid = (int) $rollout['id'];
        $freshPoll = gmdate('Y-m-d H:i:s', time() + 10);

        // Wave 1 launch & complete
        $r = $rolloutSvc->advance($rid, 'alice');
        self::assertSame('running', $r['waves'][0]['status']);
        DB::table('devices')->where('device_id', 101)->update(['last_polled' => $freshPoll]);
        $r = $rolloutSvc->advance($rid, 'alice');
        self::assertSame('completed', $r['waves'][0]['status']);
        self::assertSame(1, $r['current_wave']);

        // Wave 2 launch & complete
        $r = $rolloutSvc->advance($rid, 'alice');
        self::assertSame('running', $r['waves'][1]['status']);
        DB::table('devices')->where('device_id', 102)->update(['last_polled' => $freshPoll]);
        $r = $rolloutSvc->advance($rid, 'alice');
        self::assertSame('completed', $r['waves'][1]['status']);
        self::assertSame(2, $r['current_wave']);

        // Wave 3 launch & complete -> rollout completed + approval permanently marked 'executed'
        $r = $rolloutSvc->advance($rid, 'alice');
        self::assertSame('running', $r['waves'][2]['status']);
        DB::table('devices')->where('device_id', 103)->update(['last_polled' => $freshPoll]);
        $r = $rolloutSvc->advance($rid, 'alice');
        self::assertSame('completed', $r['status']);
        self::assertSame(3, $r['completed_devices']);
        self::assertCount(3, $fakeClient->triggered);

        $finalAppr = $approvals->find((int) $rolloutAppr['id']);
        self::assertSame('executed', $finalAppr['status']);
    }

    public function testScopedUserViewingExternalTaskInIpModeWithBinaryDeviceColumn(): void
    {
        $GLOBALS['__semaphore_test_config']['semaphore.target_field'] = 'ip';

        DB::table('devices')->insert([
            'device_id' => 201,
            'hostname' => 'sw-site-a',
            'ip' => inet_pton('10.20.30.40'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos8',
            'version' => '8.10.1',
            'last_polled' => gmdate('Y-m-d H:i:s'),
        ]);
        DB::table('devices')->insert([
            'device_id' => 202,
            'hostname' => 'sw-site-b',
            'ip' => inet_pton('10.20.30.99'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos8',
            'version' => '8.10.1',
            'last_polled' => gmdate('Y-m-d H:i:s'),
        ]);

        // Verify our fake Device model reproduces LibreNMS's inet_ntop text accessor while raw original is packed binary
        $loaded = \App\Models\Device::query()->find(201);
        self::assertSame('10.20.30.40', $loaded->ip);
        self::assertSame(inet_pton('10.20.30.40'), $loaded->getRawOriginal('ip'));

        // Configure Gate: scoped user #5 can ONLY view device 201 (not admin, not global-read, cannot view 202)
        $gate = \Illuminate\Support\Facades\Facade::getFacadeApplication()->make('gate');
        $gate->policy = static function (object $user, string $ability, mixed $subject): bool {
            if ($ability === 'view' && $subject instanceof \App\Models\Device) {
                return (int) $subject->device_id === 201;
            }

            return false;
        };

        $scopedUser = (object) ['user_id' => 5, 'username' => 'scoped-eng'];
        $authz = new TaskAuthorizationService(new RunRecordStore());

        // External task targeting 10.20.30.40 -> ALLOWED for scoped user
        self::assertTrue($authz->canViewTask($scopedUser, ['id' => 999, 'project_id' => 3, 'limit' => '10.20.30.40']));

        // External task targeting unauthorized IP 10.20.30.99 -> DENIED
        self::assertFalse($authz->canViewTask($scopedUser, ['id' => 998, 'project_id' => 3, 'limit' => '10.20.30.99']));

        // External task mixing authorized + unauthorized IP -> DENIED
        self::assertFalse($authz->canViewTask($scopedUser, ['id' => 997, 'project_id' => 3, 'limit' => '10.20.30.40,10.20.30.99']));

        // External task passing hostname in IP mode -> DENIED (strict field match, no mixed hostname/IP)
        self::assertFalse($authz->canViewTask($scopedUser, ['id' => 996, 'project_id' => 3, 'limit' => 'sw-site-a']));
    }

    public function testLimitMismatchKeepsLockHeldAndPreservesAmbiguousStatusWithTaskId(): void
    {
        $fakeClient = $this->makeFakeSemaphoreClient(returnEmptyLimit: true);
        $realTasks = new TaskService($fakeClient);
        $lockMap = [];
        $locks = new DeviceLockService($this->makeMemoryLockBackend($lockMap), $this->makeMemoryUnlockBackend($lockMap));
        $runs = new RunRecordStore();

        $orchestrator = new ExecutionOrchestrator(
            $realTasks,
            new MaintenanceService(),
            $runs,
            $locks,
            new DeviceStateSnapshotService(),
        );

        DB::table('devices')->insert([
            'device_id' => 10,
            'hostname' => 'sw1.example',
            'ip' => inet_pton('10.0.0.10'),
            'status' => 1,
            'disabled' => 0,
            'os' => 'aos8',
            'version' => '8.10.1',
        ]);

        $res = $orchestrator->execute(new ExecutionRequest(
            projectId: 3,
            template: ['id' => 9, 'name' => 'Quick Check'],
            targets: ['sw1.example'],
            allDeviceIds: [10],
            uncoveredIds: [10],
            maintenanceMinutes: 0,
            userId: 5,
            username: 'alice',
        ));

        self::assertNotNull($res['errorResponse']);
        self::assertSame(504, $res['errorResponse']->getStatusCode());
        $data = $res['errorResponse']->getData(true);
        self::assertTrue($data['limit_violation']);
        self::assertTrue($data['stop_succeeded']);
        self::assertSame(1001, $data['task_id']);
        self::assertSame(['project/3/tasks/1001/stop'], $fakeClient->stopped);

        // Lock MUST still be held on device 10
        self::assertArrayHasKey(10, $lockMap);

        // Run record MUST preserve task_id=1001 AND status='ambiguous_timeout' (not overwritten to 'submitted')
        $runRow = DB::table(RunRecordStore::TABLE)->where('task_id', 1001)->first();
        self::assertNotNull($runRow);
        self::assertSame('ambiguous_timeout', $runRow->status);
    }

    private function makeFakeSemaphoreClient(bool $returnEmptyLimit = false): SemaphoreClient
    {
        return new class($returnEmptyLimit) extends SemaphoreClient {
            /** @var list<array<string,mixed>> */
            public array $triggered = [];
            /** @var list<string> */
            public array $stopped = [];
            private int $nextId = 1001;
            private bool $returnEmptyLimit;

            public function __construct(bool $returnEmptyLimit)
            {
                $this->returnEmptyLimit = $returnEmptyLimit;
            }

            public function get(string $path): array
            {
                if (str_ends_with($path, '/templates')) {
                    return [
                        [
                            'id' => 7,
                            'name' => 'Core Upgrade',
                            'allow_override_branch_in_task' => true,
                            'task_params' => ['allow_override_limit' => true],
                            'survey_vars' => [
                                ['name' => 'vlan', 'title' => 'VLAN', 'type' => 'int', 'required' => true],
                            ],
                        ],
                        [
                            'id' => 9,
                            'name' => 'Quick Check',
                            'task_params' => ['allow_override_limit' => true],
                        ],
                        [
                            'id' => 12,
                            'name' => 'Firmware Rollout',
                            'task_params' => ['allow_override_limit' => true],
                        ],
                    ];
                }
                if (preg_match('#^project/\d+/tasks/(\d+)$#', $path, $m)) {
                    $tid = (int) $m[1];

                    return [
                        'id' => $tid,
                        'project_id' => 3,
                        'status' => 'success',
                        'limit' => $this->returnEmptyLimit ? '' : 'sw1.example',
                    ];
                }

                return [];
            }

            public function post(string $path, array $payload = []): array
            {
                if (str_ends_with($path, '/stop')) {
                    $this->stopped[] = $path;

                    return [];
                }
                $id = $this->nextId++;
                $task = [
                    'id' => $id,
                    'template_id' => (int) ($payload['template_id'] ?? 0),
                    'project_id' => 3,
                    'status' => 'running',
                    'limit' => $this->returnEmptyLimit ? '' : (string) ($payload['limit'] ?? ''),
                ];
                $this->triggered[] = $task;

                return $task;
            }
        };
    }

    private function makeNoopTopology(): TopologyPlannerService
    {
        return new class extends TopologyPlannerService {
            public function loadTopologyEdges(array $deviceIds): array
            {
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
