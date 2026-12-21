<?php

declare(strict_types=1);

/**
 * Behavioral tests for v0.36.0 security review fixes:
 * - ChangeApprovalService::validateApprovedRecord():
 *     - rejects empty device_ids (fail closed)
 *     - rejects expired approvals
 *     - rejects consumption by a different requester
 *     - rejects tampered params_hash
 *     - accepts exact match
 * - ChangeApprovalService::verifyServiceNowTicket():
 *     - rejects encoded-query injection characters (^OR, ^NQ) even with loose regex
 * - TaskService::trigger():
 *     - refuses templates with task_params.allow_override_limit = false
 *     - stops task and throws if Semaphore returns a mismatched limit
 * - SettingsService::testConnection():
 *     - refuses to reuse saved token for a different URL
 */

$root = dirname(__DIR__);

// Minimal class stubs for standalone PHP execution (no Laravel bootstrap needed)
if (! function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}
if (! function_exists('config')) {
    $GLOBALS['__cfg'] = [
        'semaphore.project_id' => '3',
        'semaphore.url' => 'https://sem.example.test',
        'semaphore.token' => 'saved-secret-token',
        'semaphore.allow_http' => false,
        'semaphore.servicenow_ticket_regex' => '/.*/', // Intentionally loose admin regex
        'semaphore.servicenow_url' => 'https://sn.example.test',
        'semaphore.servicenow_token' => 'sn-tok',
    ];
    function config(string $key, mixed $default = null): mixed
    {
        return $GLOBALS['__cfg'][$key] ?? $default;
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

// --- 1. ChangeApprovalService::validateApprovedRecord behavioral checks ---
$now = 1797000000;
$hash = hash('sha256', 'exact-params');
$validRec = [
    'id' => 42,
    'status' => 'approved',
    'project_id' => 3,
    'template_id' => 7,
    'requester_user_id' => 10,
    'expires_at' => gmdate('c', $now + 3600),
    'payload' => ['device_ids' => [1, 2], 'params_hash' => $hash],
];

$check(ChangeApprovalService::validateApprovedRecord($validRec, 3, 7, [1], 10, $hash, $now)['valid'] === true, 'valid approval accepted');

$emptyScope = $validRec;
$emptyScope['payload'] = ['device_ids' => []];
$check(ChangeApprovalService::validateApprovedRecord($emptyScope, 3, 7, [1], 10, $hash, $now)['valid'] === false, 'empty device_ids fails closed');

$expired = $validRec;
$expired['expires_at'] = gmdate('c', $now - 60);
$check(ChangeApprovalService::validateApprovedRecord($expired, 3, 7, [1], 10, $hash, $now)['valid'] === false, 'expired approval rejected');

$check(ChangeApprovalService::validateApprovedRecord($validRec, 3, 7, [1], 99, $hash, $now)['valid'] === false, 'different requester rejected');

$check(ChangeApprovalService::validateApprovedRecord($validRec, 3, 7, [1], 10, hash('sha256', 'tampered'), $now)['valid'] === false, 'tampered params_hash rejected');

// --- 2. ServiceNow encoded-query injection blocked despite loose regex ---
$inj = ChangeApprovalService::verifyServiceNowTicket('CHG123456^ORstate=1');
$check($inj['format_valid'] === false && $inj['verified'] === false, 'ServiceNow encoded-query injection blocked even with /.*/ regex');

$badScheme = ChangeApprovalService::verifyServiceNowTicket('CHG0012345', [], $now, null, 'http://sn.example.test', 'tok');
$check($badScheme['verified'] === false && $badScheme['approval'] === 'invalid_url', 'ServiceNow rejects plain HTTP URL when allow_http=false');

// --- 3. TaskService::trigger behavioral checks for allow_override_limit & returned limit ---
final class FakeLimitClient extends SemaphoreClient
{
    public array $stopped = [];
    public array $templatesResp = [];
    public array $postResp = [];

    public function __construct() {}

    public function get(string $path): array
    {
        if (str_contains($path, '/templates')) {
            return $this->templatesResp;
        }
        return [];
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

$client = new FakeLimitClient();
$client->templatesResp = [
    [
        'id' => 7,
        'name' => 'No Limit Template',
        'task_params' => ['allow_override_limit' => false],
    ],
];
$svc = new TaskService($client);
$blocked = false;
try {
    $svc->trigger(7, ['sw1.example'], 'alice', projectId: 3);
} catch (InvalidArgumentException $e) {
    $blocked = str_contains($e->getMessage(), 'allow_override_limit');
}
$check($blocked, 'TaskService::trigger refuses template with allow_override_limit=false');

$client->templatesResp = [
    [
        'id' => 8,
        'name' => 'Mismatch Limit Template',
        'task_params' => ['allow_override_limit' => true],
    ],
];
$client->postResp = ['id' => 555, 'template_id' => 8, 'status' => 'running', 'limit' => 'all'];
$stoppedOnMismatch = false;
try {
    $svc->trigger(8, ['sw1.example'], 'alice', projectId: 3);
} catch (RuntimeException $e) {
    $stoppedOnMismatch = str_contains($e->getMessage(), 'unexpected limit');
}
$check($stoppedOnMismatch && $client->stopped === ['project/3/tasks/555/stop'], 'TaskService::trigger stops task when Semaphore returns mismatched limit');

// --- 4. Static checks for remaining v0.36.0 fixes ---
$settingsSrc = (string) file_get_contents($root . '/src/Services/SettingsService.php');
$check(str_contains($settingsSrc, '$base !== $savedBase'), 'SettingsService::testConnection refuses saved token for different URL');
$check(! str_contains($settingsSrc, "env('SEMAPHORE_TOKEN'"), 'SettingsService::viewData does not call env() at runtime');
$check(str_contains($settingsSrc, "config('semaphore.manage_project', false)"), 'SettingsService::viewData defaults manage_project to false');

$clientSrc = (string) file_get_contents($root . '/src/Services/SemaphoreClient.php');
$check(str_contains($clientSrc, "'allow_redirects' => false"), 'SemaphoreClient disables redirects');
$check(str_contains($clientSrc, 'is missing or unreadable'), 'SemaphoreClient fails loudly on bad CA bundle');

$orchSrc = (string) file_get_contents($root . '/src/Services/ExecutionOrchestrator.php');
$check(str_contains($orchSrc, 'ChangeApprovalService::verifyServiceNowTicket('), 'ExecutionOrchestrator performs live ServiceNow verification when configured');

$ecoSrc = (string) file_get_contents($root . '/src/Http/Controllers/SemaphoreEcosystemController.php');
$check(str_contains($ecoSrc, 'read_only_mode'), 'createAiProposal checks read_only_mode');

$compSrc = (string) file_get_contents($root . '/src/Http/Controllers/SemaphoreComplianceController.php');
$check(str_contains($compSrc, 'canManageTask('), 'ingestAuditTask requires update via canManageTask');

$check(is_file($root . '/docs/security-model.md'), 'docs/security-model.md exists');

echo "OK: v036-security-fixes passed ({$pass} assertions)\n";
