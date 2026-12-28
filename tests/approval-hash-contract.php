<?php

declare(strict_types=1);

/**
 * Round-3 end-to-end verification tests (v1.0.3):
 * 1. Approval create (no targets, raw survey w/ empty optional) vs execute (with targets, normalized survey) => MATCH!
 *    And changed git_branch => REJECTED!
 * 2. Non-AI POST /plugin/semaphore/approvals route & controller store() method exist.
 * 3. TaskAuthorizationService::userAllowsLimitTokens() keys IP map with getRawOriginal('ip') / inet_pton().
 * 4. ExecutionOrchestrator calls markSubmitted() BEFORE markAmbiguousTimeout() on LimitMismatchException.
 */

$root = dirname(__DIR__);

if (! function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}
if (! function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}

require_once $root . '/src/Services/ChangeApprovalService.php';

use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;

$pass = 0;
$check = static function (bool $cond, string $label) use (&$pass): void {
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
};

// 1. Real approval create-path hash (NO targets, raw survey with whitespace + empty optional key)
$createHash = ChangeApprovalService::computeCanonicalParamsHash([
    'project_id' => 3,
    'template_id' => 7,
    'device_ids' => [10, 20],
    'dry_run' => false,
    'diff' => false,
    'tags' => 'upgrade',
    'skip_tags' => '',
    'git_branch' => 'main',
    'survey' => ['vlan' => ' 20 ', 'optional_empty' => ''],
]);

// Execution-path hash (WITH targets, normalized survey without empty key, reordered device_ids)
$execHash = ChangeApprovalService::computeCanonicalParamsHash([
    'project_id' => 3,
    'template_id' => 7,
    'device_ids' => [20, 10],
    'targets' => ['sw2.example', 'sw1.example'],
    'dry_run' => false,
    'diff' => false,
    'tags' => 'upgrade',
    'skip_tags' => '',
    'git_branch' => 'main',
    'survey' => ['vlan' => 20],
]);

$check($createHash === $execHash, 'create-path hash (no targets, raw survey) matches exec-path hash (with targets, normalized survey)');

$now = 1797000000;
$record = [
    'id' => 50,
    'status' => 'approved',
    'project_id' => 3,
    'template_id' => 7,
    'requester_user_id' => 5,
    'params_hash' => $createHash,
    'expires_at' => gmdate('c', $now + 3600),
    'payload' => ['device_ids' => [10, 20], 'params_hash' => $createHash],
];

$check(ChangeApprovalService::validateApprovedRecord($record, 3, 7, [10, 20], 5, $execHash, $now)['valid'] === true, 'matching execution succeeds end-to-end');

$tamperedHash = ChangeApprovalService::computeCanonicalParamsHash([
    'project_id' => 3,
    'template_id' => 7,
    'device_ids' => [10, 20],
    'targets' => ['sw1.example', 'sw2.example'],
    'dry_run' => false,
    'diff' => false,
    'tags' => 'upgrade',
    'skip_tags' => '',
    'git_branch' => 'evil-branch',
    'survey' => ['vlan' => 20],
]);
$check(ChangeApprovalService::validateApprovedRecord($record, 3, 7, [10, 20], 5, $tamperedHash, $now)['valid'] === false, 'tampered git_branch is rejected');

// 2. Non-AI approval request endpoint
$routes = (string) file_get_contents($root . '/routes/web.php');
$check(str_contains($routes, 'semaphore.approvals.store'), 'POST /plugin/semaphore/approvals route registered');
$apCtrl = (string) file_get_contents($root . '/src/Http/Controllers/SemaphoreApprovalController.php');
$check(str_contains($apCtrl, 'public function store('), 'SemaphoreApprovalController::store exists');

// 3. IP lookup map uses getRawOriginal('ip') / inet_pton()
$authSrc = (string) file_get_contents($root . '/src/Services/TaskAuthorizationService.php');
$check(str_contains($authSrc, "getRawOriginal('ip')") && str_contains($authSrc, '@inet_pton((string) $dev->ip)'), 'IP map keys use getRawOriginal(ip) with inet_pton fallback');

// 4. LimitMismatchException marks submitted BEFORE ambiguous timeout so status is NOT overwritten
$orchSrc = (string) file_get_contents($root . '/src/Services/ExecutionOrchestrator.php');
$catchPos = strpos($orchSrc, 'catch (LimitMismatchException $e)');
$subPos = $catchPos !== false ? strpos($orchSrc, 'markSubmitted($recordId, $e->taskId)', $catchPos) : false;
$ambPos = $catchPos !== false ? strpos($orchSrc, 'markAmbiguousTimeout($recordId)', $catchPos) : false;
$check($subPos !== false && $ambPos !== false && $subPos < $ambPos, 'markSubmitted called BEFORE markAmbiguousTimeout on LimitMismatchException');

echo "OK: round3-e2e passed ({$pass} assertions)\n";
