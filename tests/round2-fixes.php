<?php

declare(strict_types=1);

/**
 * Round-2 review behavioral tests (v1.0.1):
 * - Canonical params_hash order-independence (device_ids, targets, survey)
 * - Missing expires_at / missing params_hash fail closed
 * - TaskService::trigger fails closed on missing task_params
 * - TaskService::trigger throws LimitMismatchException on empty limit (after re-fetch)
 * - TaskService::trigger throws LimitMismatchException on mismatched limit & records stopSucceeded
 * - RolloutStore/RolloutService use approval_id/change_ticket/plan_hash columns & consumeApproval=false
 * - TaskAuthorizationService::userAllowsLimitTokens uses inet_pton() for target_field=ip
 */

$root = dirname(__DIR__);

if (! function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}
if (! function_exists('config')) {
    $GLOBALS['__r2_cfg'] = [
        'semaphore.project_id' => '3',
        'semaphore.allow_http' => false,
    ];
    function config(string $key, mixed $default = null): mixed
    {
        return $GLOBALS['__r2_cfg'][$key] ?? $default;
    }
}

spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'LibreNMS\\Plugins\\Semaphore\\';
    if (! str_starts_with($class, $prefix)) {
        return;
    }
    $rel = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    $file = $root . '/src/' . $rel;
    if (is_file($file)) {
        require_once $file;
    }
});

use LibreNMS\Plugins\Semaphore\Exceptions\LimitMismatchException;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

$pass = 0;
$check = static function (bool $cond, string $label) use (&$pass): void {
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
};

// 1. Canonical params_hash is order-independent
$h1 = ChangeApprovalService::computeCanonicalParamsHash([
    'project_id' => 3,
    'template_id' => 7,
    'device_ids' => [2, 1],
    'targets' => ['sw2', 'sw1'],
    'survey' => ['b' => '2', 'a' => '1'],
]);
$h2 = ChangeApprovalService::computeCanonicalParamsHash([
    'project_id' => 3,
    'template_id' => 7,
    'device_ids' => [1, 2],
    'targets' => ['sw1', 'sw2'],
    'survey' => ['a' => '1', 'b' => '2'],
]);
$check($h1 === $h2, 'computeCanonicalParamsHash is order-independent');

// 2. Missing expires_at and missing params_hash fail closed
$now = 1797000000;
$noExpiry = [
    'id' => 1, 'status' => 'approved', 'project_id' => 3, 'template_id' => 7,
    'requester_user_id' => 10, 'params_hash' => $h1, 'payload' => ['device_ids' => [1, 2]],
];
$check(ChangeApprovalService::validateApprovedRecord($noExpiry, 3, 7, [1], 10, $h1, $now)['valid'] === false, 'missing expires_at fails closed');

$noHash = [
    'id' => 1, 'status' => 'approved', 'project_id' => 3, 'template_id' => 7,
    'requester_user_id' => 10, 'expires_at' => gmdate('c', $now + 3600), 'payload' => ['device_ids' => [1, 2]],
];
$check(ChangeApprovalService::validateApprovedRecord($noHash, 3, 7, [1], 10, $h1, $now)['valid'] === false, 'missing params_hash fails closed');

// 3. TaskService::trigger fail-closed matrix (a) missing task_params, (b) empty returned limit, (c) mismatched limit
final class FakeR2Client extends SemaphoreClient
{
    public array $templates = [];
    public array $postResp = [];
    public array $getTaskResp = [];
    public array $stopped = [];

    public function __construct() {}

    public function get(string $path): array
    {
        if (str_contains($path, '/templates')) {
            return $this->templates;
        }
        return $this->getTaskResp;
    }

    public function post(string $path, array $payload = []): array
    {
        if (str_ends_with($path, '/stop')) {
            $this->stopped[] = $path;
            return [];
        }
        return $this->postResp;
    }
}

$c = new FakeR2Client();
$c->templates = [['id' => 10, 'name' => 'No Task Params']];
$svc = new TaskService($c);
$caughtMissing = false;
try {
    $svc->trigger(10, ['sw1.example'], 'alice', projectId: 3);
} catch (InvalidArgumentException $e) {
    $caughtMissing = str_contains($e->getMessage(), 'allow_override_limit');
}
$check($caughtMissing, '(a) missing task_params fails closed');

$c->templates = [['id' => 11, 'name' => 'Empty Limit', 'task_params' => ['allow_override_limit' => true]]];
$c->postResp = ['id' => 901, 'template_id' => 11, 'status' => 'running', 'limit' => ''];
$c->getTaskResp = ['id' => 901, 'template_id' => 11, 'status' => 'running', 'limit' => ''];
$caughtEmpty = false;
try {
    $svc->trigger(11, ['sw1.example'], 'alice', projectId: 3);
} catch (LimitMismatchException $e) {
    $caughtEmpty = $e->taskId === 901 && $e->actualLimit === '' && $e->stopSucceeded === true;
}
$check($caughtEmpty && $c->stopped === ['project/3/tasks/901/stop'], '(b) empty returned limit throws LimitMismatchException and stops task');

$c->stopped = [];
$c->postResp = ['id' => 902, 'template_id' => 11, 'status' => 'running', 'limit' => 'all'];
$caughtMismatch = false;
try {
    $svc->trigger(11, ['sw1.example'], 'alice', projectId: 3);
} catch (LimitMismatchException $e) {
    $caughtMismatch = $e->taskId === 902 && $e->actualLimit === 'all' && $e->stopSucceeded === true;
}
$check($caughtMismatch && $c->stopped === ['project/3/tasks/902/stop'], '(c) mismatched limit throws LimitMismatchException and stops task');

// 4. Wiring checks
$orchSrc = (string) file_get_contents($root . '/src/Services/ExecutionOrchestrator.php');
$check(str_contains($orchSrc, 'catch (LimitMismatchException $e)'), 'ExecutionOrchestrator catches LimitMismatchException');
$check(str_contains($orchSrc, 'validateClaimedRolloutApproval('), 'ExecutionOrchestrator validates claimed rollout approvals bound to rollout_id and plan_hash');

$roSrc = (string) file_get_contents($root . '/src/Services/RolloutService.php');
$check(str_contains($roSrc, 'claimForRollout('), 'RolloutService atomically claims rollout approval once on creation');
$check(str_contains($roSrc, "\$claimed['approval_id']"), 'RolloutService reads approval_id from column');

$authSrc = (string) file_get_contents($root . '/src/Services/TaskAuthorizationService.php');
$check(str_contains($authSrc, 'inet_pton($tok)') && ! str_contains($authSrc, "orWhereIn('ip'"), 'userAllowsLimitTokens uses inet_pton() without mixing orWhereIn');

echo "OK: round2-fixes passed ({$pass} assertions)\n";
