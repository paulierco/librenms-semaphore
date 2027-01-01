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
}

namespace LibreNMS\Plugins\Semaphore\Tests {

    use App\Models\Device;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Facade;
    use Illuminate\Support\Facades\Schema;
    use InvalidArgumentException;
    use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreTaskController;
    use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
    use LibreNMS\Plugins\Semaphore\Services\DeviceLockService;
    use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
    use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
    use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
    use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
    use LibreNMS\Plugins\Semaphore\Services\TaskService;
    use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;
    use PHPUnit\Framework\TestCase;

    final class ApprovalRequestAndEvaluateTest extends TestCase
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
                'semaphore.approval_ttl_hours' => 24,
                'semaphore.lock_ttl_seconds' => 1800,
                'semaphore.target_field' => 'hostname',
                'semaphore.preflight_enforce' => false,
                'semaphore.servicenow_require_ticket' => false,
            ];
            SqliteTestHarness::bootAndMigrate();
            $this->ensureSupportTables();
            $this->installAuthorizeGate();
        }

        public function testReasonDoesNotAffectCanonicalParamsHashAndWaitingCountExcludesSelf(): void
        {
            $approvals = new ChangeApprovalService();
            $created = $approvals->createRequest([
                'project_id' => 3,
                'template_id' => 7,
                'template_name' => 'Core Upgrade',
                'risk_level' => 'high',
                'required_approvals' => 1,
                'change_ticket' => 'CHG0012345',
                'requester_user_id' => 10,
                'requester_username' => 'alice',
                'reason' => 'Monthly security patching',
                'payload' => [
                    'device_ids' => [100],
                    'target_hostnames' => ['sw-core-01'],
                    'prepared_params' => [
                        'dry_run' => false,
                        'diff' => true,
                        'tags' => '',
                        'skip_tags' => '',
                        'git_branch' => 'main',
                        'survey' => ['vlan_id' => '230'],
                    ],
                ],
            ]);

            $expectedHash = ChangeApprovalService::computeCanonicalParamsHash([
                'project_id' => 3,
                'template_id' => 7,
                'device_ids' => [100],
                'dry_run' => false,
                'diff' => true,
                'tags' => '',
                'skip_tags' => '',
                'git_branch' => 'main',
                'survey' => ['vlan_id' => '230'],
            ]);
            self::assertSame($expectedHash, $created['params_hash']);
            self::assertSame('Monthly security patching', $created['payload']['reason']);

            // Waiting count: requester sees 0; global admin sees 1; ineligible role (engineer) sees 0;
            // out-of-scope senior approver (allowed_projects=[9]) sees 0; in-scope senior sees 1.
            self::assertSame(0, $approvals->waitingCountForApprover(10, 3, true));
            self::assertSame(1, $approvals->waitingCountForApprover(20, 3, true));
            self::assertSame(0, $approvals->waitingCountForApprover(20, 3, false, null));
            self::assertSame(0, $approvals->waitingCountForApprover(20, 3, false, ['role' => 'engineer', 'scope' => []]));
            self::assertSame(0, $approvals->waitingCountForApprover(20, 3, false, ['role' => 'senior', 'scope' => ['allowed_projects' => [9]]]));
            self::assertSame(1, $approvals->waitingCountForApprover(20, 3, false, ['role' => 'senior', 'scope' => ['allowed_projects' => [3]]]));

            // Expired pending request must NOT be counted
            $approvals->createRequest([
                'project_id' => 3,
                'template_id' => 7,
                'template_name' => 'Expired Req',
                'risk_level' => 'high',
                'required_approvals' => 1,
                'requester_user_id' => 10,
                'requester_username' => 'alice',
                'expires_at' => gmdate('Y-m-d H:i:s', time() - 3600),
                'payload' => ['device_ids' => [100]],
            ]);
            self::assertSame(1, $approvals->waitingCountForApprover(20, 3, true));

            // Self-approval MUST be refused
            try {
                $approvals->approve((int) $created['id'], 10, 'alice');
                self::fail('Expected self-approval to fail');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('Separation of duties', $e->getMessage());
            }

            // Different approver succeeds
            $approved = $approvals->approve((int) $created['id'], 20, 'bob');
            self::assertSame('approved', $approved['status']);
            self::assertSame(0, $approvals->waitingCountForApprover(20, 3, true));

            // Exact params validate; tampered params fail; expired fails; claimed replay fails
            self::assertTrue(ChangeApprovalService::validateApprovedRecord($approved, 3, 7, [100], 10, $expectedHash)['valid']);
            self::assertFalse(ChangeApprovalService::validateApprovedRecord($approved, 3, 7, [100], 10, 'tampered-hash')['valid']);

            $expired = $approved;
            $expired['expires_at'] = gmdate('Y-m-d H:i:s', time() - 3600);
            self::assertFalse(ChangeApprovalService::validateApprovedRecord($expired, 3, 7, [100], 10, $expectedHash)['valid']);

            // Claim once succeeds, second claim refused
            self::assertTrue($approvals->claimApproved((int) $created['id'], 3, 7, [100], 10, $expectedHash));
            self::assertFalse($approvals->claimApproved((int) $created['id'], 3, 7, [100], 10, $expectedHash));
        }

        public function testEvaluateEndpointReportsChecksAndLockWithoutSideEffects(): void
        {
            DB::table('devices')->insert([
                'device_id' => 101,
                'hostname' => 'dc1-access-sw07',
                'ip' => inet_pton('10.8.0.7'),
                'status' => 1,
                'disabled' => 0,
                'os' => 'aos8',
                'version' => '8.10.1',
                'last_polled' => date('Y-m-d H:i:s'),
            ]);

            $policyStore = new TemplatePolicyStore();
            $policyStore->upsert([
                'project_id' => 3,
                'template_id' => 7,
                'risk_level' => 'critical',
                'supported_os' => ['aos8'],
                'supported_models' => [],
                'require_maintenance' => false,
                'require_backup' => false,
                'require_approval' => true,
                'max_parallel_hosts' => null,
            ]);

            $locks = new DeviceLockService();
            self::assertTrue($locks->acquire([101], 'active-run-xyz', 1800)['acquired']);
            self::assertSame(['active-run-xyz'], array_values($locks->activeLocksFor([101])));

            $fakeClient = new class extends SemaphoreClient {
                public function __construct() {}

                public function get(string $path): array
                {
                    if ($path === 'project/3/templates') {
                        return [
                            [
                                'id' => 7,
                                'project_id' => 3,
                                'name' => 'Upgrade Firmware',
                                'playbook' => 'upgrade.yml',
                                'survey_vars' => [
                                    ['name' => 'target_ver', 'title' => 'Target version', 'type' => 'string', 'required' => true],
                                ],
                                'allow_override_branch_in_task' => true,
                                'task_params' => ['allow_override_limit' => true],
                            ],
                        ];
                    }

                    return [];
                }
            };

            $controller = new SemaphoreTaskController();
            $req = Request::create('/plugin/semaphore/evaluate', 'POST', [
                'project_id' => 3,
                'template_id' => 7,
                'device_id' => 101,
                'survey' => ['target_ver' => '8.10.107.R01'],
                'maintenance_minutes' => 60,
            ]);
            $req->setUserResolver(static fn () => (object) ['user_id' => 10, 'username' => 'alice', 'level' => 10]);

            $res = $controller->evaluate(
                $req,
                new TaskService($fakeClient),
                new MaintenanceService(),
                new DeviceStateSnapshotService(),
                $locks,
                $policyStore,
            );
            self::assertSame(200, $res->getStatusCode());
            $data = $res->getData(true);
            self::assertTrue($data['ok']);
            self::assertTrue($data['approval_required']);
            self::assertSame(2, $data['required_approvals']);
            self::assertFalse($data['can_run']);
            self::assertSame(['target_ver' => 'Target version'], $data['survey_labels']);

            $checksByKey = [];
            foreach ($data['checks'] as $c) {
                $checksByKey[$c['key']] = $c;
            }
            self::assertSame('ok', $checksByKey['compatible']['status']);
            self::assertSame('block', $checksByKey['lock']['status']);
            self::assertSame('warn', $checksByKey['approval']['status']);

            // Side-effect check: no run record was created, and lock owner is untouched
            self::assertSame(0, DB::table(RunRecordStore::TABLE)->count());
            self::assertSame('active-run-xyz', $locks->activeLocksFor([101])[101] ?? null);
        }

        public function testFullControllerAndOrchestratorApprovalLifecycleWithConfirmText(): void
        {
            $GLOBALS['__semaphore_test_config']['semaphore.rbac_enabled'] = false;
            DB::table('devices')->insert([
                'device_id' => 201,
                'hostname' => 'sw-critical-01',
                'ip' => inet_pton('10.9.0.1'),
                'status' => 1,
                'disabled' => 0,
                'os' => 'aos8',
                'version' => '8.10.1',
                'last_polled' => date('Y-m-d H:i:s'),
            ]);

            $policyStore = new TemplatePolicyStore();
            $policyStore->upsert([
                'project_id' => 3,
                'template_id' => 7,
                'risk_level' => 'critical', // requires_confirm=true AND required_approvals=2
                'supported_os' => ['aos8'],
                'supported_models' => [],
                'require_maintenance' => false,
                'require_backup' => false,
                'require_approval' => true,
                'max_parallel_hosts' => null,
            ]);

            $fakeClient = new class extends SemaphoreClient {
                public int $nextId = 900;
                /** @var list<array<string,mixed>> */
                public array $triggered = [];

                public function __construct() {}

                public function get(string $path): array
                {
                    if ($path === 'project/3/templates') {
                        return [
                            [
                                'id' => 7,
                                'project_id' => 3,
                                'name' => 'Critical AOS8 Upgrade',
                                'playbook' => 'upgrade.yml',
                                'survey_vars' => [
                                    ['name' => 'target_ver', 'title' => 'Target version', 'type' => 'string', 'required' => true],
                                ],
                                'allow_override_branch_in_task' => true,
                                'task_params' => ['allow_override_limit' => true],
                            ],
                        ];
                    }

                    return [];
                }

                public function post(string $path, array $payload = []): array
                {
                    $this->triggered[] = $payload;

                    return [
                        'id' => $this->nextId++,
                        'project_id' => 3,
                        'template_id' => (int) ($payload['template_id'] ?? 0),
                        'status' => 'running',
                        'limit' => (string) ($payload['limit'] ?? ''),
                    ];
                }
            };

            $tasks = new TaskService($fakeClient);
            $approvals = new ChangeApprovalService();
            $rbac = new \LibreNMS\Plugins\Semaphore\Services\AutomationRbacService();
            $apprCtrl = new \LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreApprovalController();

            $requester = (object) ['user_id' => 10, 'username' => 'alice', 'level' => 5];
            $approver1 = (object) ['user_id' => 20, 'username' => 'bob', 'level' => 10];
            $approver2 = (object) ['user_id' => 30, 'username' => 'carol', 'level' => 10];

            // 1. Create request through real SemaphoreApprovalController::store()
            $storeReq = Request::create('/plugin/semaphore/approvals', 'POST', [
                'project_id' => 3,
                'template_id' => 7,
                'device_ids' => [201],
                'dry_run' => false,
                'diff' => true,
                'git_branch' => 'main',
                'survey' => ['target_ver' => '8.10.107.R01'],
                'reason' => 'Critical patching',
            ]);
            $storeReq->setUserResolver(static fn () => $requester);
            $storeRes = $apprCtrl->store($storeReq, $tasks, $approvals, $policyStore);
            self::assertSame(201, $storeRes->getStatusCode(), (string) $storeRes->getContent());
            $approvalId = (int) $storeRes->getData(true)['approval']['id'];
            self::assertSame(2, (int) $storeRes->getData(true)['approval']['required_approvals']);

            // 2. Requester trying to approve own request -> 422 refused
            $selfApprReq = Request::create("/plugin/semaphore/approvals/{$approvalId}/approve", 'POST');
            $selfApprReq->setUserResolver(static fn () => $requester);
            $selfApprRes = $apprCtrl->approve($approvalId, $selfApprReq, $approvals, $rbac);
            self::assertSame(422, $selfApprRes->getStatusCode());

            // 3. Approve by 2 distinct users -> status becomes 'approved'
            $a1Req = Request::create("/plugin/semaphore/approvals/{$approvalId}/approve", 'POST');
            $a1Req->setUserResolver(static fn () => $approver1);
            $a1Res = $apprCtrl->approve($approvalId, $a1Req, $approvals, $rbac);
            self::assertSame(200, $a1Res->getStatusCode());
            self::assertSame('pending', $a1Res->getData(true)['approval']['status']);

            $a2Req = Request::create("/plugin/semaphore/approvals/{$approvalId}/approve", 'POST');
            $a2Req->setUserResolver(static fn () => $approver2);
            $a2Res = $apprCtrl->approve($approvalId, $a2Req, $approvals, $rbac);
            self::assertSame(200, $a2Res->getStatusCode());
            self::assertSame('approved', $a2Res->getData(true)['approval']['status']);

            $lockMap = [];
            $locks = new DeviceLockService(
                static function (int $id, string $owner) use (&$lockMap): bool {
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
            $orchestrator = new \LibreNMS\Plugins\Semaphore\Services\ExecutionOrchestrator(
                $tasks,
                new MaintenanceService(),
                new RunRecordStore(),
                $locks,
                new DeviceStateSnapshotService(),
                $approvals,
                $rbac,
                $policyStore,
            );

            $baseTpl = [
                'id' => 7,
                'name' => 'Critical AOS8 Upgrade',
                'allowLimit' => true,
                'allowBranch' => true,
                'allowDiff' => true,
                'task_params' => ['allow_override_limit' => true, 'allow_override_branch_in_task' => true],
            ];

            // 4. Approved run with mismatched params hash -> refused (403), approval remains unconsumed
            $tampered = $orchestrator->execute(new \LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest(
                projectId: 3,
                template: $baseTpl,
                targets: ['sw-critical-01'],
                allDeviceIds: [201],
                uncoveredIds: [],
                maintenanceMinutes: 0,
                userId: 10,
                username: 'alice',
                diff: true,
                gitBranch: 'evil-branch',
                survey: ['target_ver' => '8.10.107.R01'],
                approvalId: $approvalId,
                confirmText: 'sw-critical-01',
                confirmExpected: 'sw-critical-01',
            ));
            self::assertNotNull($tampered['errorResponse']);
            self::assertSame(403, $tampered['errorResponse']->getStatusCode());
            self::assertCount(0, $fakeClient->triggered);

            // 5. Approved run of requires_confirm template WITHOUT confirm_text -> 422 confirm_mismatch, approval unconsumed
            $noConfirm = $orchestrator->execute(new \LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest(
                projectId: 3,
                template: $baseTpl,
                targets: ['sw-critical-01'],
                allDeviceIds: [201],
                uncoveredIds: [],
                maintenanceMinutes: 0,
                userId: 10,
                username: 'alice',
                diff: true,
                gitBranch: 'main',
                survey: ['target_ver' => '8.10.107.R01'],
                approvalId: $approvalId,
                confirmText: '',
                confirmExpected: 'sw-critical-01',
            ));
            self::assertNotNull($noConfirm['errorResponse']);
            self::assertSame(422, $noConfirm['errorResponse']->getStatusCode());
            self::assertSame('confirm_mismatch', $noConfirm['errorResponse']->getData(true)['error_code']);
            self::assertCount(0, $fakeClient->triggered);

            // 6. Matching params + matching confirm_text + approval_id -> SUCCEEDS!
            $ok = $orchestrator->execute(new \LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest(
                projectId: 3,
                template: $baseTpl,
                targets: ['sw-critical-01'],
                allDeviceIds: [201],
                uncoveredIds: [],
                maintenanceMinutes: 0,
                userId: 10,
                username: 'alice',
                diff: true,
                gitBranch: 'main',
                survey: ['target_ver' => '8.10.107.R01'],
                approvalId: $approvalId,
                confirmText: 'sw-critical-01',
                confirmExpected: 'sw-critical-01',
            ));
            self::assertNull($ok['errorResponse'], $ok['errorResponse'] ? (string) $ok['errorResponse']->getContent() : '');
            self::assertCount(1, $fakeClient->triggered);
            $lockMap = [];

            // 7. Reusing the same approval -> refused (403)
            $reused = $orchestrator->execute(new \LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest(
                projectId: 3,
                template: $baseTpl,
                targets: ['sw-critical-01'],
                allDeviceIds: [201],
                uncoveredIds: [],
                maintenanceMinutes: 0,
                userId: 10,
                username: 'alice',
                diff: true,
                gitBranch: 'main',
                survey: ['target_ver' => '8.10.107.R01'],
                approvalId: $approvalId,
                confirmText: 'sw-critical-01',
                confirmExpected: 'sw-critical-01',
            ));
            self::assertNotNull($reused['errorResponse']);
            self::assertSame(403, $reused['errorResponse']->getStatusCode());
            self::assertCount(1, $fakeClient->triggered);

            // 8. Expired approval -> refused (403)
            $expReq = Request::create('/plugin/semaphore/approvals', 'POST', [
                'project_id' => 3,
                'template_id' => 7,
                'device_ids' => [201],
                'dry_run' => false,
                'diff' => true,
                'git_branch' => 'main',
                'survey' => ['target_ver' => '8.10.107.R01'],
            ]);
            $expReq->setUserResolver(static fn () => $requester);
            $expId = (int) $apprCtrl->store($expReq, $tasks, $approvals, $policyStore)->getData(true)['approval']['id'];
            $apprCtrl->approve($expId, $a1Req, $approvals, $rbac);
            $apprCtrl->approve($expId, $a2Req, $approvals, $rbac);
            DB::table(ChangeApprovalService::TABLE)->where('id', $expId)->update([
                'expires_at' => gmdate('Y-m-d H:i:s', time() - 3600),
            ]);
            $expiredRes = $orchestrator->execute(new \LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest(
                projectId: 3,
                template: $baseTpl,
                targets: ['sw-critical-01'],
                allDeviceIds: [201],
                uncoveredIds: [],
                maintenanceMinutes: 0,
                userId: 10,
                username: 'alice',
                diff: true,
                gitBranch: 'main',
                survey: ['target_ver' => '8.10.107.R01'],
                approvalId: $expId,
                confirmText: 'sw-critical-01',
                confirmExpected: 'sw-critical-01',
            ));
            self::assertNotNull($expiredRes['errorResponse']);
            self::assertSame(403, $expiredRes['errorResponse']->getStatusCode());
            self::assertCount(1, $fakeClient->triggered);
        }

        public function testEvaluateMatchesPolicyGuardDryRunBypassAndChecksRbac(): void
        {
            DB::table('devices')->insert([
                'device_id' => 202,
                'hostname' => 'sw-eval-rbac',
                'ip' => inet_pton('10.9.0.2'),
                'status' => 1,
                'disabled' => 0,
                'os' => 'aos8',
                'version' => '8.10.1',
                'last_polled' => date('Y-m-d H:i:s'),
            ]);

            $policyStore = new TemplatePolicyStore();
            $policyStore->upsert([
                'project_id' => 3,
                'template_id' => 7,
                'risk_level' => 'high',
                'supported_os' => ['aos8'],
                'supported_models' => [],
                'require_maintenance' => false,
                'require_backup' => false,
                'require_approval' => true,
                'max_parallel_hosts' => null,
            ]);

            $fakeClient = new class extends SemaphoreClient {
                public function __construct() {}

                public function get(string $path): array
                {
                    if ($path === 'project/3/templates') {
                        return [
                            [
                                'id' => 7,
                                'project_id' => 3,
                                'name' => 'Safe Dry Check',
                                'playbook' => 'check.yml',
                                'allow_override_branch_in_task' => true,
                                'task_params' => ['allow_override_limit' => true],
                            ],
                        ];
                    }

                    return [];
                }
            };

            $controller = new SemaphoreTaskController();
            $locks = new DeviceLockService();

            // Dry run when template is NOT in SEMAPHORE_SAFE_DRY_RUN_TEMPLATES -> MUST NOT bypass approval/confirm
            $GLOBALS['__semaphore_test_config']['semaphore.safe_dry_run_templates'] = '';
            $GLOBALS['__semaphore_test_config']['semaphore.rbac_enabled'] = false;
            $dryReq = Request::create('/plugin/semaphore/evaluate', 'POST', [
                'project_id' => 3,
                'template_id' => 7,
                'device_id' => 202,
                'dry_run' => true,
            ]);
            $dryReq->setUserResolver(static fn () => (object) ['user_id' => 10, 'username' => 'alice', 'level' => 5]);
            $dryRes = $controller->evaluate($dryReq, new TaskService($fakeClient), new MaintenanceService(), new DeviceStateSnapshotService(), $locks, $policyStore);
            self::assertTrue($dryRes->getData(true)['approval_required']);
            self::assertTrue($dryRes->getData(true)['confirm_required']);
            self::assertFalse($dryRes->getData(true)['can_run']);

            // RBAC enabled with no role assigned -> can_run=false and 'rbac' blocker check present
            $GLOBALS['__semaphore_test_config']['semaphore.rbac_enabled'] = true;
            $rbacReq = Request::create('/plugin/semaphore/evaluate', 'POST', [
                'project_id' => 3,
                'template_id' => 7,
                'device_id' => 202,
                'dry_run' => false,
            ]);
            $rbacReq->setUserResolver(static fn () => (object) ['user_id' => 999, 'username' => 'norole', 'level' => 5]);
            $rbacRes = $controller->evaluate($rbacReq, new TaskService($fakeClient), new MaintenanceService(), new DeviceStateSnapshotService(), $locks, $policyStore);
            $rbacData = $rbacRes->getData(true);
            self::assertFalse($rbacData['can_run']);
            $keys = array_column($rbacData['checks'], 'status', 'key');
            self::assertSame('block', $keys['rbac'] ?? null);
        }

        private function ensureSupportTables(): void
        {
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
            if (! Schema::hasTable('devices')) {
                return;
            }
            if (! Schema::hasColumn('devices', 'hardware')) {
                Schema::table('devices', static function (Blueprint $table): void {
                    $table->string('hardware', 128)->nullable();
                });
            }
        }

        private function installAuthorizeGate(): void
        {
            $container = Facade::getFacadeApplication();
            $gate = new class {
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
                    return new class {
                        public function allows(string $ability, mixed $subject = null): bool
                        {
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
