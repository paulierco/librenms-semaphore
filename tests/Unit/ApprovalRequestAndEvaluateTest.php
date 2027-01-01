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
