<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\DeviceLockService;
use LibreNMS\Plugins\Semaphore\Services\DeviceTimelineService;
use LibreNMS\Plugins\Semaphore\Services\RolloutStore;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use PHPUnit\Framework\TestCase;

final class DeviceTimelineServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SqliteTestHarness::bootAndMigrate();
    }

    public function testAggregatesRunsApprovalsRolloutsMaintenanceAndLocksWithFiltering(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $runs = new RunRecordStore();
        $rid = $runs->createPending(3, 7, 5, 'alice', [42], 88, ['dry_run' => false]);
        $runs->markSubmitted($rid, 501);
        $runs->markTerminalStatus($rid, 'success', $now);

        $approvals = new ChangeApprovalService();
        $approvals->createRequest([
            'project_id' => 3,
            'template_id' => 7,
            'template_name' => 'Upgrade AOS8',
            'risk_level' => 'high',
            'change_ticket' => 'CHG0012345',
            'requester_user_id' => 5,
            'requester_username' => 'alice',
            'payload' => ['device_ids' => [42]],
        ]);

        DB::table(RolloutStore::TABLE)->insert([
            'project_id' => 3,
            'name' => 'Plant Upgrade',
            'template_id' => 7,
            'user_id' => 5,
            'username' => 'alice',
            'status' => 'running',
            'config_json' => json_encode([]),
            'waves_json' => json_encode([['device_ids' => [42], 'status' => 'running']]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table(DeviceLockService::TABLE)->insert([
            'device_id' => 42,
            'owner' => 'run-abc',
            'expires_at' => time() + 600,
        ]);

        // Unrelated device must return empty timeline
        $svc = new DeviceTimelineService();
        self::assertSame([], $svc->forDevice(999));

        $all = $svc->forDevice(42);
        $types = array_unique(array_column($all, 'type'));
        self::assertContains('run', $types);
        self::assertContains('maintenance', $types);
        self::assertContains('approval', $types);
        self::assertContains('rollout', $types);
        self::assertContains('lock', $types);

        $onlyRuns = $svc->forDevice(42, 'run');
        self::assertCount(1, $onlyRuns);
        self::assertSame('Task #501', $onlyRuns[0]['title']);

        $onlyApprovals = $svc->forDevice(42, 'approval');
        self::assertCount(1, $onlyApprovals);
        self::assertStringContainsString('Upgrade AOS8', $onlyApprovals[0]['title']);
    }
}
