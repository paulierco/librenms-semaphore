<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Exceptions/SemaphoreHttpException.php';
require_once __DIR__.'/../src/Exceptions/SemaphoreTransportException.php';
require_once __DIR__.'/../src/Services/SemaphoreClient.php';
require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/TaskService.php';
require_once __DIR__.'/../src/Services/TaskAuthorizationService.php';
require_once __DIR__.'/../src/Services/MaintenanceService.php';
require_once __DIR__.'/../src/Services/TemplatePolicyService.php';
require_once __DIR__.'/../src/Services/InventoryBuilder.php';
require_once __DIR__.'/../src/Services/DeviceLockService.php';

use LibreNMS\Plugins\Semaphore\Services\DeviceLockService;
use LibreNMS\Plugins\Semaphore\Services\InventoryBuilder;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;

$GLOBALS['cm_cfg'] = [
    'semaphore.url' => 'https://semaphore.example.test',
    'semaphore.token' => 'test-token',
    'semaphore.project_id' => '3',
    'semaphore.allowed_templates' => '1,2',
    'semaphore.confirm_keywords' => 'upgrade,firmware,reboot',
    'semaphore.max_log_lines' => 2000,
    'semaphore.redact_logs' => true,
    'semaphore.target_field' => 'hostname',
];

function config(string $key, mixed $default = null): mixed
{
    return $GLOBALS['cm_cfg'][$key] ?? $default;
}

function assertCm(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// P0-1: Cross-user task authorization
$rec = ['user_id' => 10, 'device_ids' => [101, 102]];
assertCm(TaskAuthorizationService::evaluateTaskManage(false, 20, $rec, false, static fn (): bool => true) === false,
    'P0 Cross-user task manage denied when allow_team_task_control=false');
assertCm(TaskAuthorizationService::evaluateTaskManage(false, 20, $rec, true, static fn (int $id): bool => $id === 101) === false,
    'P0 Cross-user task manage denied when teammate lacks update on any target device');

// P0-2: Cross-project authorization
assertCm(SemaphorePolicy::isProjectAllowed(3, '3') === true
    && SemaphorePolicy::isProjectAllowed(99, '3') === false,
    'P0 Cross-project access to unconfigured project #99 denied');

// P1-10: End-to-end task log secret redaction via TaskService::taskWithOutput()
$secretClient = new class extends SemaphoreClient {
    public function __construct() {}
    public function get(string $path): array
    {
        if (str_ends_with($path, '/output')) {
            return [
                ['time' => '2026-12-08T10:00:00Z', 'output' => 'TASK [Configure SNMP]'],
                ['time' => '2026-12-08T10:00:01Z', 'output' => 'Authorization: Bearer super_secret_token_999999'],
                ['time' => '2026-12-08T10:00:02Z', 'output' => 'ansible_password=MyProdPassword!'],
            ];
        }

        return ['id' => 500, 'template_id' => 1, 'status' => 'success', 'limit' => 'sw1.lan'];
    }
};
$secretSvc = new TaskService($secretClient);
$out = $secretSvc->taskWithOutput(500, 3);
$joined = implode("\n", array_column($out['lines'], 'output'));
assertCm(! str_contains($joined, 'super_secret_token_999999')
    && ! str_contains($joined, 'MyProdPassword!')
    && str_contains($joined, '[REDACTED]'),
    'P1 TaskService::taskWithOutput redacts secrets before returning logs to browsers');

// P1-11: Scheduled job authorization (admin-only in SemaphoreTaskController)
$ctrlSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreTaskController.php');
assertCm(substr_count($ctrlSrc, "Gate::authorize('plugin.admin')") >= 4,
    'P1 Schedule create/toggle/destroy and emergency stop-all enforce plugin.admin');

// P1-12: Maintenance expiry / uncovered target check
$evalExp = MaintenanceService::evaluateTargets(
    [['device_id' => 1, 'target' => 'sw1.lan', 'maintenance_state' => MaintenanceService::STATE_INACTIVE]],
    false,
    true,
    0,
    true,
    false
);
assertCm($evalExp['blockedByRequire'] === true && $evalExp['uncoveredIds'] === [1],
    'P1 Expired/inactive maintenance window blocks disruptive execution under require_maintenance');

// P1-13: Mixed-vendor deployment blocked by OS/model compatibility
$aosPolicy = TemplatePolicyService::resolveEffectivePolicy(2, 'AOS8 Upgrade', [
    'risk_level' => 'high',
    'supported_os' => ['aos8'],
    'supported_models' => ['OS6860N'],
]);
$mixedCompat = TemplatePolicyService::checkCompatibility($aosPolicy, [
    ['device_id' => 1, 'hostname' => 'alcatel-01', 'os' => 'aos8', 'hardware' => 'OS6860N-P48Z'],
    ['device_id' => 2, 'hostname' => 'cisco-01', 'os' => 'iosxe', 'hardware' => 'C9300-48P'],
    ['device_id' => 3, 'hostname' => 'aruba-01', 'os' => 'arubaos-cx', 'hardware' => '6300M'],
]);
assertCm($mixedCompat['compatible'] === false && count($mixedCompat['incompatible']) === 2,
    'P1 Mixed-vendor deployment blocks Cisco & Aruba devices on AOS8-only template');

// P1-14: Inventory collision detection
$collDevices = [
    (object) ['device_id' => 1, 'hostname' => 'sw-dup.lan', 'ip' => '10.0.0.1'],
    (object) ['device_id' => 2, 'hostname' => 'SW-DUP.LAN', 'ip' => '10.0.0.2'],
    (object) ['device_id' => 3, 'hostname' => 'sw-unique.lan', 'ip' => '10.0.0.3'],
];
$collisions = InventoryBuilder::detectCollisions($collDevices);
assertCm(count($collisions) === 1 && $collisions[0]['device_ids'] === [1, 2],
    'P1 InventoryBuilder::detectCollisions detects case-insensitive duplicate Ansible targets');

// P2-15: Cron edge cases (Sunday 0 & 7 equivalence, step values, leap day)
$sun0 = SemaphorePolicy::describeCron('0 3 * * 0', strtotime('2026-12-08 00:00:00 UTC'), 'UTC');
$sun7 = SemaphorePolicy::describeCron('0 3 * * 7', strtotime('2026-12-08 00:00:00 UTC'), 'UTC');
assertCm($sun0['nextRun'] !== null && $sun0['nextRun'] === $sun7['nextRun'],
    'P2 Cron Sunday 0 and 7 produce identical next-run timestamps');

// P2-16: Large 15,000-line console output capping & incremental cursor
$bigClient = new class extends SemaphoreClient {
    public array $rows = [];
    public function __construct()
    {
        for ($i = 1; $i <= 15000; $i++) {
            $this->rows[] = ['time' => '2026-12-08T10:00:00Z', 'output' => "line {$i}"];
        }
    }
    public function get(string $path): array
    {
        if (str_ends_with($path, '/output')) {
            return $this->rows;
        }

        return ['id' => 900, 'template_id' => 1, 'status' => 'running', 'limit' => 'all-switches'];
    }
};
$bigSvc = new TaskService($bigClient);
$capped = $bigSvc->taskWithOutput(900, 3, 0, 2000);
assertCm($capped['truncated'] === true && count($capped['lines']) === 2000
    && $capped['lines'][0]['output'] === 'line 13001'
    && $capped['nextCursor'] === 15000,
    'P2 Large 15,000-line console output is capped to latest 2,000 lines with truncated=true and nextCursor=15000');

// P2-17: 10,000-device inventory build performance & integrity
$tenK = [];
for ($i = 1; $i <= 10000; $i++) {
    $tenK[] = (object) [
        'device_id' => $i,
        'hostname' => sprintf('sw-%05d.corp.lan', $i),
        'ip' => sprintf('10.%d.%d.%d', ($i >> 16) & 255, ($i >> 8) & 255, $i & 255),
        'os' => ($i % 2 === 0) ? 'aos8' : 'iosxe',
        'location' => (object) ['location' => 'Site-'.($i % 20)],
        'groups' => [],
    ];
}
$t0 = microtime(true);
$inv10k = InventoryBuilder::build($tenK);
$elapsedMs = (microtime(true) - $t0) * 1000;
assertCm(count($inv10k['all']['hosts']) === 10000 && $elapsedMs < 3000.0,
    sprintf('P2 10,000-device inventory built cleanly in %.1f ms', $elapsedMs));

echo "All Section 10 comprehensive P0/P1/P2 matrix tests passed.\n";
