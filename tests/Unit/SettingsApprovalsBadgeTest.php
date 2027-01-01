<?php

declare(strict_types=1);

namespace {
    if (! function_exists('app')) {
        function app(?string $abstract = null, array $parameters = []): mixed
        {
            $container = \Illuminate\Support\Facades\Facade::getFacadeApplication()
                ?? \Illuminate\Container\Container::getInstance();

            return $abstract === null ? $container : $container->make($abstract, $parameters);
        }
    }
}

namespace LibreNMS\Plugins\Semaphore\Tests {

    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Facade;
    use LibreNMS\Plugins\Semaphore\Services\AutomationRbacService;
    use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
    use LibreNMS\Plugins\Semaphore\Services\SettingsService;
    use PHPUnit\Framework\TestCase;

    final class SettingsApprovalsBadgeTest extends TestCase
{
    private bool $isAdmin = false;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__semaphore_test_config'] = [
            'semaphore.url' => '',
            'semaphore.token' => '',
            'semaphore.project_id' => '0',
            'semaphore.allow_http' => false,
            'semaphore.read_only_mode' => false,
            'semaphore.auto_validation' => true,
            'semaphore.approval_ttl_hours' => 24,
        ];
        SqliteTestHarness::bootAndMigrate();
        $this->isAdmin = false;
        $self = $this;
        $gate = new class($self) {
            public function __construct(private readonly SettingsApprovalsBadgeTest $owner)
            {
            }

            public function allows(string $ability): bool
            {
                return $ability === 'plugin.admin' ? $this->owner->isAdminFlag() : true;
            }

            public function forUser(mixed $user): self
            {
                return $this;
            }
        };
        $app = Facade::getFacadeApplication();
        $app->instance('gate', $gate);
        $app->instance(\Illuminate\Contracts\Auth\Access\Gate::class, $gate);
        Facade::clearResolvedInstance(\Illuminate\Contracts\Auth\Access\Gate::class);
        Facade::clearResolvedInstance('gate');
    }

    public function isAdminFlag(): bool
    {
        return $this->isAdmin;
    }

    public function testViewDataUsesWaitingCountForApprover(): void
    {
        $approvals = new ChangeApprovalService();
        $basePayload = [
            'device_ids' => [100],
            'target_hostnames' => ['sw-01'],
            'prepared_params' => [
                'dry_run' => false,
                'diff' => false,
                'tags' => '',
                'skip_tags' => '',
                'git_branch' => 'main',
                'survey' => [],
            ],
        ];

        // Pending request by user 10 on project 3 (eligible for admin and senior scoped to project 3)
        $r1 = $approvals->createRequest([
            'project_id' => 3,
            'template_id' => 7,
            'template_name' => 'Upgrade A',
            'risk_level' => 'high',
            'required_approvals' => 1,
            'requester_user_id' => 10,
            'requester_username' => 'alice',
            'reason' => 'Upgrade',
            'payload' => $basePayload,
        ]);

        // Pending request by user 20 on project 9 (out of scope for senior scoped to project 3)
        $approvals->createRequest([
            'project_id' => 9,
            'template_id' => 8,
            'template_name' => 'Upgrade B',
            'risk_level' => 'high',
            'required_approvals' => 1,
            'requester_user_id' => 20,
            'requester_username' => 'bob',
            'reason' => 'Upgrade B',
            'payload' => $basePayload,
        ]);

        // Expired pending request by user 30 on project 3 (must be excluded for everyone)
        $expired = $approvals->createRequest([
            'project_id' => 3,
            'template_id' => 9,
            'template_name' => 'Expired Upgrade',
            'risk_level' => 'high',
            'required_approvals' => 1,
            'requester_user_id' => 30,
            'requester_username' => 'carol',
            'reason' => 'Expired',
            'payload' => $basePayload,
        ]);
        DB::table(ChangeApprovalService::TABLE)
            ->where('id', (int) $expired['id'])
            ->update(['expires_at' => gmdate('Y-m-d H:i:s', time() - 3600)]);

        $settings = new SettingsService();

        // Admin user 10: excludes self-requested r1 and expired, counts only project 9 request (1)
        $this->isAdmin = true;
        $adminData = $settings->viewData((object) ['user_id' => 10, 'exists' => true]);
        self::assertSame(1, $adminData['waitingApprovalsCount']);

        // Admin user 99: sees both non-expired requests (2), excludes expired
        $adminOther = $settings->viewData((object) ['user_id' => 99, 'exists' => true]);
        self::assertSame(2, $adminOther['waitingApprovalsCount']);

        // Non-admin user 20 with no RBAC role: ineligible -> 0
        $this->isAdmin = false;
        $noRole = $settings->viewData((object) ['user_id' => 20, 'exists' => true]);
        self::assertSame(0, $noRole['waitingApprovalsCount']);

        // Non-admin user 20 with senior role scoped to project 3: only r1 (1)
        (new AutomationRbacService())->assignRole(20, 'bob', 'senior', ['allowed_projects' => [3]]);
        $seniorData = $settings->viewData((object) ['user_id' => 20, 'exists' => true]);
        self::assertSame(1, $seniorData['waitingApprovalsCount']);
        self::assertGreaterThan(0, (int) $r1['id']);
    }
}
}
