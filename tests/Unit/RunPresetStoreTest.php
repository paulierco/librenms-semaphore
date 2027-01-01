<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\Services\RunPresetStore;
use PHPUnit\Framework\TestCase;

final class RunPresetStoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SqliteTestHarness::bootAndMigrate();
        RunPresetStore::resetTableCheckCache();
    }

    public function testMigrationCreatesAndDropsPresetsTable(): void
    {
        self::assertTrue(Schema::hasTable(RunPresetStore::TABLE));
        $mig = require dirname(__DIR__, 2).'/database/migrations/2027_01_01_000022_create_semaphore_run_presets_table.php';
        $mig->down();
        self::assertFalse(Schema::hasTable(RunPresetStore::TABLE));
        $mig->up();
        self::assertTrue(Schema::hasTable(RunPresetStore::TABLE));
    }

    public function testPersonalVsSharedScopingAndPermissions(): void
    {
        $store = new RunPresetStore();

        $personal = $store->create([
            'project_id' => 3,
            'template_id' => 7,
            'name' => 'Alice Dry Run',
            'is_shared' => false,
            'target_mode' => 'adhoc',
            'device_ids' => [10, 20],
            'survey' => ['vlan_id' => '230'],
            'dry_run' => true,
            'maintenance_minutes' => 0,
        ], 10, 'alice', false);

        // Non-admin without manage_project CANNOT create shared preset
        try {
            $store->create([
                'project_id' => 3,
                'template_id' => 7,
                'name' => 'Team Preset',
                'is_shared' => true,
            ], 10, 'alice', false);
            self::fail('Expected shared preset without permission to throw');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('manage_project', $e->getMessage());
        }

        $shared = $store->create([
            'project_id' => 3,
            'template_id' => 7,
            'name' => 'Team Canary',
            'is_shared' => true,
            'target_mode' => 'adhoc',
            'device_ids' => [10],
            'maintenance_minutes' => 30,
        ], 1, 'admin', true);

        // Alice sees both her personal and the shared preset; Bob sees only shared
        self::assertSame(['Team Canary', 'Alice Dry Run'], array_column($store->listVisible(10, 3), 'name'));
        self::assertSame(['Team Canary'], array_column($store->listVisible(20, 3), 'name'));

        // Bob cannot delete Alice's personal preset or the shared preset
        try {
            $store->delete((int) $personal['id'], 20, false);
            self::fail('Expected Bob deleting Alice personal preset to throw');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->delete((int) $shared['id'], 20, false);
            self::fail('Expected Bob deleting shared preset to throw');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Alice can delete her personal preset; admin with manage_project can delete shared
        self::assertTrue($store->delete((int) $personal['id'], 10, false));
        self::assertTrue($store->delete((int) $shared['id'], 1, true));
        self::assertSame([], $store->listVisible(10, 3));
    }
}
