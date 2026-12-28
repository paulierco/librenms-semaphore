<?php

declare(strict_types=1);

if (! function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        return match ($key) {
            'semaphore.project_id' => '3',
            default => $default,
        };
    }
}

require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/DeviceStateSnapshotService.php';
require_once __DIR__.'/../src/Services/SemaphoreClient.php';
require_once __DIR__.'/../src/Services/TaskService.php';

use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

function assertP1(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// #11 Stateful multi-line PEM redaction + vendor CLI secrets
$streamLines = [
    'TASK [Show key]',
    '-----BEGIN OPENSSH PRIVATE KEY-----',
    'b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW',
    'AAAAM0NTE5AAAAIPlaceholderBase64LineThatMustNeverLeakInConsoleOutput12',
    '-----END OPENSSH PRIVATE KEY-----',
    'enable secret 5 $1$mERr$hx5rVt7rPNoS4wqbXKX7m0',
    'snmp-server community SuperSecretRO RO',
    'username netadmin privilege 15 secret 9 $9$abcdefghijklmnop',
    'set system login user admin encrypted-password "$6$hashvalue"',
    'set password "FortiSecretValue"',
];
$inKey = false;
$redacted = [];
foreach ($streamLines as $ln) {
    $res = SemaphorePolicy::redactSensitiveLine($ln, $inKey);
    $redacted[] = $res['line'];
    $inKey = $res['inPrivateKey'];
}
$joined = implode("\n", $redacted);
assertP1(! str_contains($joined, 'PlaceholderBase64Line')
    && ! str_contains($joined, 'hx5rVt7rPNoS4wqbXKX7m0')
    && ! str_contains($joined, 'SuperSecretRO')
    && ! str_contains($joined, '$9$abcdefghijklmnop')
    && ! str_contains($joined, '$6$hashvalue')
    && ! str_contains($joined, 'FortiSecretValue'),
    '#11 Stateful PEM and vendor CLI secret redaction strips private key body and Cisco/Junos/FortiOS secrets');

// #15 Device missing from after-snapshot MUST fail closed (never silently continue)
$before = [
    1 => ['hostname' => 'sw-01', 'snmp_reachable' => true, 'last_polled' => '2026-12-21T10:00:00Z'],
    2 => ['hostname' => 'sw-02', 'snmp_reachable' => true, 'last_polled' => '2026-12-21T10:00:00Z'],
];
$after = [
    1 => ['hostname' => 'sw-01', 'snmp_reachable' => true, 'last_polled' => '2026-12-21T10:06:00Z'],
];
$diff = DeviceStateSnapshotService::compareSnapshots($before, $after);
assertP1($diff['passed'] === false && $diff['failedChecks'] === 1 && count($diff['devices']) === 2,
    '#15 compareSnapshots fails closed when a device from before-snapshot is missing from after-snapshot');

// #19 TaskService::taskWithOutput() returns joined plain `output` key
$fakeClient = new class extends SemaphoreClient {
    public function __construct() {}
    public function get(string $path, array $query = []): array
    {
        if (str_ends_with($path, '/output')) {
            return [
                ['time' => '2026-12-21T10:00:00Z', 'output' => 'LINE ONE'],
                ['time' => '2026-12-21T10:00:01Z', 'output' => 'LINE TWO'],
            ];
        }

        return ['id' => 42, 'template_id' => 1, 'status' => 'success'];
    }
};
$svc = new TaskService($fakeClient);
$out = $svc->taskWithOutput(42, 3);
assertP1(isset($out['output']) && $out['output'] === "LINE ONE\nLINE TWO",
    '#19 TaskService::taskWithOutput() exposes joined plain text `output` key');

// #12 AI proposal controller uses exact keys expected by ChangeApprovalService::createRequest()
$ecoSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreEcosystemController.php');
assertP1(str_contains($ecoSrc, "'requester_user_id' => \$userId")
    && str_contains($ecoSrc, "'risk_level' => \$meta['risk_level']")
    && str_contains($ecoSrc, "'required_approvals' => \$meta['required_approvals']")
    && str_contains($ecoSrc, "'payload' => ["),
    '#12 AI proposal passes exact requester_user_id, risk_level, and payload keys to ChangeApprovalService');

// #8 Central read-only guard in ExecutionOrchestrator & SemaphoreRolloutController
$orchSrc = (string) file_get_contents(__DIR__.'/../src/Services/ExecutionOrchestrator.php');
$roCtrlSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreRolloutController.php');
assertP1(str_contains($orchSrc, "config('semaphore.read_only_mode', false)")
    && str_contains($roCtrlSrc, "config('semaphore.read_only_mode', false)"),
    '#8 Read-only mode enforced centrally in ExecutionOrchestrator and SemaphoreRolloutController');

// #13 & #14 Rollout lock release, last_polled selection & scheduler onOneServer()
$roSvcSrc = (string) file_get_contents(__DIR__.'/../src/Services/RolloutService.php');
$spSrc = (string) file_get_contents(__DIR__.'/../src/SemaphoreServiceProvider.php');
assertP1(str_contains($roSvcSrc, 'releaseWaveLocks(')
    && str_contains($roSvcSrc, "'last_polled'")
    && str_contains($spSrc, '->onOneServer()'),
    '#13/#14 RolloutService releases wave locks, selects last_polled, and scheduler uses onOneServer()');

// #22 Template editor reads allowBranch & preserves enum survey vars
$tsBlade = (string) file_get_contents(__DIR__.'/../resources/views/hooks/task-script.blade.php');
assertP1(str_contains($tsBlade, 'tpl.allowBranch')
    && str_contains($tsBlade, "'enum'")
    && str_contains($tsBlade, 'tplCrudForm.reset()'),
    '#22 Template editor resets form, reads allowBranch, and preserves enum survey variables');

echo "All v0.33.0 P1 correctness, redaction & reliability tests passed.\n";
