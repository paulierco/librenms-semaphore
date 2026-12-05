<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SemaphoreClient.php';
require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/TaskService.php';
require_once __DIR__.'/../src/Services/ProjectManagementService.php';

use LibreNMS\Plugins\Semaphore\Services\ProjectManagementService;
use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

$GLOBALS['sem_cfg'] = [
    'semaphore.url' => 'https://semaphore.example.test',
    'semaphore.token' => 'test-token',
    'semaphore.project_id' => '3',
    'semaphore.template_cache_seconds' => 0,
    'semaphore.allowed_templates' => '',
    'semaphore.confirm_keywords' => 'upgrade,reboot',
    'semaphore.show_direct_link' => true,
    'semaphore.max_group_hosts' => 50,
    'semaphore.manage_project' => true,
];

function config(string $key, mixed $default = null): mixed
{
    return $GLOBALS['sem_cfg'][$key] ?? $default;
}

function assertOk(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

final class FakeManageClient extends SemaphoreClient
{
    /** @var list<array{method:string,path:string,payload:array<string,mixed>}> */
    public array $calls = [];

    protected function request(string $method, string $path, array $payload = []): array
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'payload' => $payload];

        return match ("{$method} {$path}") {
            'POST project/3/templates' => ['id' => 21, 'name' => $payload['name'], 'playbook' => $payload['playbook']],
            'PUT project/3/templates/21' => [],
            'DELETE project/3/templates/21' => [],
            'POST project/3/views' => ['id' => 9, 'title' => $payload['title'], 'position' => $payload['position']],
            'DELETE project/3/views/9' => [],
            'POST project/3/repositories' => ['id' => 4, 'name' => $payload['name'], 'git_url' => $payload['git_url'], 'git_branch' => $payload['git_branch']],
            'DELETE project/3/repositories/4' => [],
            'POST project/3/inventory' => ['id' => 5, 'name' => $payload['name'], 'type' => $payload['type']],
            'DELETE project/3/inventory/5' => [],
            'POST project/3/environment' => ['id' => 6, 'name' => $payload['name'], 'json' => $payload['json']],
            'DELETE project/3/environment/6' => [],
            'POST project/3/keys' => ['id' => 7, 'name' => $payload['name'], 'type' => $payload['type'], 'ssh' => ['private_key' => 'SECRET']],
            'DELETE project/3/keys/7' => [],
            'PUT project/3/repositories/4' => [],
            'PUT project/3/inventory/5' => [],
            'PUT project/3/environment/6' => [],
            'POST project/3/integrations' => ['id' => 8, 'name' => $payload['name'], 'template_id' => $payload['template_id']],
            'DELETE project/3/integrations/8' => [],
            'PUT project/3' => [],
            'POST projects' => ['id' => 10, 'name' => $payload['name']],
            'POST projects/restore' => ['id' => 11, 'name' => 'Restored Switches'],
            'POST project/3/users' => [],
            'PUT project/3/users/42' => [],
            'DELETE project/3/users/42' => [],
            'GET project/3/integrations/8/aliases' => [['id' => 30, 'alias' => 'abc123']],
            'POST project/3/integrations/8/aliases' => ['id' => 31, 'alias' => 'xyz789'],
            'DELETE project/3/integrations/8/aliases/31' => [],
            'GET project/3/integrations/8/matchers' => [['id' => 40, 'name' => 'Alert', 'match_type' => 'body', 'method' => 'equals', 'body_data_type' => 'json', 'key' => 'state', 'value' => 'alert']],
            'POST project/3/integrations/8/matchers' => ['id' => 41],
            'DELETE project/3/integrations/8/matchers/41' => [],
            'GET project/3/integrations/8/values' => [['id' => 50, 'name' => 'Host', 'value_source' => 'body', 'body_data_type' => 'json', 'key' => 'hostname', 'variable' => 'target_host', 'variable_type' => 'environment']],
            'POST project/3/integrations/8/values' => ['id' => 51],
            'DELETE project/3/integrations/8/values/51' => [],
            'PUT project/3/runners/7/active' => [],
            'DELETE project/3/runners/7' => [],
            'POST users' => ['id' => 99, 'name' => $payload['name'], 'username' => $payload['username'], 'email' => $payload['email'], 'admin' => $payload['admin']],
            'DELETE users/99' => [],
            'POST user/tokens' => ['id' => 'tok_live_abc', 'created' => '2026-12-05T20:00:00Z'],
            'DELETE user/tokens/tok_live_abc' => [],
            default => throw new RuntimeException("Unexpected call: {$method} {$path}"),
        };
    }
}

$client = new FakeManageClient();
$tasks = new TaskService($client);
$mgmt = new ProjectManagementService($client, $tasks);

// 1. Task Template create/update/delete + allow_override_limit default + survey_vars.
$tpl = $mgmt->createTemplate([
    'name' => 'Switch Config Backup',
    'playbook' => 'playbooks/backup.yml',
    'repository_id' => 1,
    'inventory_id' => 2,
    'environment_id' => 3,
    'view_id' => 9,
    'type' => '',
    'survey_vars' => [['name' => 'target_tag', 'title' => 'Tag', 'type' => 'string', 'required' => true]],
], 3);
$last = end($client->calls);
assertOk($tpl['id'] === 21 && ($last['payload']['task_params']['allow_override_limit'] ?? false) === true
    && count($last['payload']['survey_vars']) === 1,
    'createTemplate() sends validated playbook, survey_vars, and enables allow_override_limit by default');

try {
    $mgmt->createTemplate(['name' => 'Bad', 'playbook' => '../etc/passwd', 'repository_id' => 1, 'inventory_id' => 2], 3);
    assertOk(false, 'directory traversal playbook path must be rejected');
} catch (InvalidArgumentException) {
    assertOk(true, 'rejected unsafe playbook path');
}

$updated = $mgmt->updateTemplate(21, ['name' => 'Updated Backup', 'playbook' => 'playbooks/backup.yml', 'repository_id' => 1, 'inventory_id' => 2], 3);
assertOk($updated['name'] === 'Updated Backup' && end($client->calls)['method'] === 'PUT',
    'updateTemplate() updates Semaphore template via PUT');

$mgmt->deleteTemplate(21, 3);
assertOk(end($client->calls)['method'] === 'DELETE' && end($client->calls)['path'] === 'project/3/templates/21',
    'deleteTemplate() deletes template via DELETE');

// 2. Views create/delete.
$view = $mgmt->createView('Upgrades', 1, 3);
assertOk($view['id'] === 9 && $view['title'] === 'Upgrades', 'createView() creates Semaphore view');
$mgmt->deleteView(9, 3);
assertOk(end($client->calls)['path'] === 'project/3/views/9', 'deleteView() deletes Semaphore view');

// 3. Repository create/delete.
$repo = $mgmt->createRepository(['name' => 'Net Repo', 'git_url' => 'https://git.example/net.git', 'git_branch' => 'main', 'ssh_key_id' => 7], 3);
assertOk($repo['id'] === 4 && $repo['git_branch'] === 'main', 'createRepository() creates Semaphore repository');
$mgmt->deleteRepository(4, 3);
assertOk(end($client->calls)['path'] === 'project/3/repositories/4', 'deleteRepository() deletes Semaphore repository');

// 4. Inventory create/delete.
$inv = $mgmt->createInventory(['name' => 'Switches Static', 'type' => 'static', 'inventory' => "[switches]\nsw1.lan", 'ssh_key_id' => 7], 3);
assertOk($inv['id'] === 5 && $inv['type'] === 'static', 'createInventory() creates Semaphore inventory');
$mgmt->deleteInventory(5, 3);
assertOk(end($client->calls)['path'] === 'project/3/inventory/5', 'deleteInventory() deletes Semaphore inventory');

// 5. Variable Group create/delete (validates JSON and never echoes json back).
$env = $mgmt->createEnvironment(['name' => 'Prod Vars', 'json' => '{"ansible_network_os":"routeros"}'], 3);
assertOk($env['id'] === 6 && ! array_key_exists('json', $env),
    'createEnvironment() validates JSON and never echoes payload back');
try {
    $mgmt->createEnvironment(['name' => 'Bad Vars', 'json' => '{not-json'], 3);
    assertOk(false, 'invalid environment JSON must be rejected');
} catch (InvalidArgumentException) {
    assertOk(true, 'rejected invalid environment JSON');
}
$mgmt->deleteEnvironment(6, 3);
assertOk(end($client->calls)['path'] === 'project/3/environment/6', 'deleteEnvironment() deletes Semaphore environment');

// 6. Key Store create/delete (write-only: never echoes private_key back).
$key = $mgmt->createKey(['name' => 'Switch SSH', 'type' => 'ssh', 'login' => 'admin', 'private_key' => '-----BEGIN KEY-----'], 3);
assertOk($key['id'] === 7 && $key['type'] === 'ssh' && ! array_key_exists('ssh', $key),
    'createKey() creates SSH key write-only without echoing secrets');
$mgmt->deleteKey(7, 3);
assertOk(end($client->calls)['path'] === 'project/3/keys/7', 'deleteKey() deletes Semaphore key');

// 7. v0.7.0 Repository / Inventory / Environment updates.
$updRepo = $mgmt->updateRepository(4, ['name' => 'Net Repo v2', 'git_url' => 'https://git.example/net.git', 'git_branch' => 'release', 'ssh_key_id' => 7], 3);
assertOk($updRepo['git_branch'] === 'release' && end($client->calls)['method'] === 'PUT', 'updateRepository() updates repo branch via PUT');
$updInv = $mgmt->updateInventory(5, ['name' => 'Switches v2', 'type' => 'static', 'inventory' => "[sw]\nsw2.lan", 'ssh_key_id' => 7], 3);
assertOk($updInv['name'] === 'Switches v2' && end($client->calls)['method'] === 'PUT', 'updateInventory() updates inventory via PUT');
$updEnv = $mgmt->updateEnvironment(6, ['name' => 'Prod Vars v2', 'json' => '{"a":1}'], 3);
assertOk($updEnv['name'] === 'Prod Vars v2' && ! array_key_exists('json', $updEnv), 'updateEnvironment() updates variable group without echoing secrets');

// 8. v0.7.0 Integrations CRUD.
$intg = $mgmt->createIntegration(['name' => 'LibreNMS Hook', 'template_id' => 21], 3);
assertOk($intg['id'] === 8 && $intg['template_id'] === 21, 'createIntegration() creates webhook integration');
$mgmt->deleteIntegration(8, 3);
assertOk(end($client->calls)['path'] === 'project/3/integrations/8', 'deleteIntegration() deletes webhook integration');

// 9. v0.7.0 Project settings, create, and restore.
$updProj = $mgmt->updateProject(['name' => 'Core Switches', 'max_parallel_tasks' => 3, 'alert' => true], 3);
assertOk($updProj['max_parallel_tasks'] === 3 && end($client->calls)['path'] === 'project/3', 'updateProject() updates project settings');
$newProj = $mgmt->createProject(['name' => 'Branch Routers', 'max_parallel_tasks' => 2]);
assertOk($newProj['id'] === 10 && $newProj['name'] === 'Branch Routers', 'createProject() creates new Semaphore project');
$restored = $mgmt->restoreProject('{"meta":{"name":"Restored Switches"},"templates":[]}');
assertOk($restored['id'] === 11, 'restoreProject() restores project from valid backup JSON');
try {
    $mgmt->restoreProject('{"invalid":true}');
    assertOk(false, 'invalid backup JSON without meta must be rejected');
} catch (InvalidArgumentException) {
    assertOk(true, 'rejected backup JSON missing meta');
}

// 10. v0.7.0 Project Team / Members & Roles.
$mgmt->addProjectUser(42, 'manager', 3);
assertOk(end($client->calls)['path'] === 'project/3/users' && end($client->calls)['payload']['role'] === 'manager', 'addProjectUser() links user with validated role');
$mgmt->updateProjectUserRole(42, 'task_runner', 3);
assertOk(end($client->calls)['method'] === 'PUT' && end($client->calls)['path'] === 'project/3/users/42', 'updateProjectUserRole() updates user role');
$mgmt->removeProjectUser(42, 3);
assertOk(end($client->calls)['method'] === 'DELETE' && end($client->calls)['path'] === 'project/3/users/42', 'removeProjectUser() removes user from project');

// 11. v0.8.0 Sync static inventory (create + overwrite).
$syncNew = $mgmt->syncStaticInventory('LibreNMS - Core', "[all]\nsw1.lan ansible_host=10.0.0.1\n", 1, 7, 0, 3);
assertOk($syncNew['action'] === 'created' && $syncNew['id'] === 5 && $syncNew['hostCount'] === 1,
    'syncStaticInventory() creates new static inventory when existingInventoryId=0');
$syncUpd = $mgmt->syncStaticInventory('LibreNMS - Core', "[all]\nsw1.lan ansible_host=10.0.0.1\n", 1, 7, 5, 3);
assertOk($syncUpd['action'] === 'updated' && $syncUpd['id'] === 5,
    'syncStaticInventory() overwrites existing static inventory when existingInventoryId>0');

// 12. v0.9.0 Integration Aliases, Matchers, and Extracted Values.
$intgDet = $mgmt->integrationDetails(8, 3);
assertOk(count($intgDet['aliases']) === 1 && $intgDet['aliases'][0]['url'] === 'https://semaphore.example.test/api/integrations/abc123'
    && count($intgDet['matchers']) === 1 && count($intgDet['values']) === 1,
    'integrationDetails() returns aliases with full webhook URLs, matchers, and extracted values');
$newAlias = $mgmt->createIntegrationAlias(8, 3);
assertOk($newAlias['id'] === 31 && str_ends_with($newAlias['url'], '/api/integrations/xyz789'), 'createIntegrationAlias() generates webhook alias URL');
$mgmt->deleteIntegrationAlias(8, 31, 3);
$newMatcher = $mgmt->createIntegrationMatcher(8, ['name' => 'Rule', 'match_type' => 'body', 'method' => 'equals', 'key' => 'state', 'value' => 'alert'], 3);
assertOk($newMatcher['id'] === 41, 'createIntegrationMatcher() creates webhook matcher');
$mgmt->deleteIntegrationMatcher(8, 41, 3);
$newVal = $mgmt->createIntegrationExtractValue(8, ['name' => 'Host', 'value_source' => 'body', 'key' => 'hostname', 'variable' => 'target_host'], 3);
assertOk($newVal['id'] === 51, 'createIntegrationExtractValue() creates payload extractor');
$mgmt->deleteIntegrationExtractValue(8, 51, 3);

// 13. v0.9.0 Project Runner active toggle & delete.
$mgmt->setRunnerActive(7, false, 3);
assertOk(end($client->calls)['path'] === 'project/3/runners/7/active' && end($client->calls)['payload'] === ['active' => false],
    'setRunnerActive() pauses remote Semaphore runner');
$mgmt->deleteRunner(7, 3);
assertOk(end($client->calls)['method'] === 'DELETE' && end($client->calls)['path'] === 'project/3/runners/7',
    'deleteRunner() removes remote Semaphore runner');

// 14. v0.9.0 Global Semaphore Users & API Tokens.
$gu = $mgmt->createGlobalUser(['name' => 'Net Ops', 'username' => 'netops', 'email' => 'netops@example.test', 'password' => 'StrongPass123!', 'admin' => false]);
assertOk($gu['id'] === 99 && ! array_key_exists('password', $gu),
    'createGlobalUser() creates user write-only without echoing password');
$mgmt->deleteGlobalUser(99);
assertOk(end($client->calls)['method'] === 'DELETE' && end($client->calls)['path'] === 'users/99',
    'deleteGlobalUser() deletes Semaphore user');
$tok = $mgmt->createApiToken();
assertOk($tok['id'] === 'tok_live_abc', 'createApiToken() generates Semaphore API token');
$mgmt->revokeApiToken('tok_live_abc');
assertOk(end($client->calls)['method'] === 'DELETE' && end($client->calls)['path'] === 'user/tokens/tok_live_abc',
    'revokeApiToken() revokes Semaphore API token');

echo "All ProjectManagementService v0.9.0 tests passed.\n";
