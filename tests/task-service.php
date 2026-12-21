<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Exceptions/SemaphoreHttpException.php';
require_once __DIR__.'/../src/Exceptions/SemaphoreTransportException.php';
require_once __DIR__.'/../src/Services/SemaphoreClient.php';
require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/TaskService.php';

use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreHttpException;
use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

$GLOBALS['sem_cfg'] = [
    'semaphore.url' => 'https://semaphore.example.test',
    'semaphore.token' => 'test-token',
    'semaphore.project_id' => '3,4',
    'semaphore.template_cache_seconds' => 0,
    'semaphore.allowed_templates' => '1,2',
    'semaphore.confirm_keywords' => 'upgrade,reboot',
    'semaphore.show_direct_link' => true,
    'semaphore.max_group_hosts' => 50,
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

final class FakeSemaphoreClient extends SemaphoreClient
{
    /** @var list<array{method:string,path:string,payload:array<string,mixed>}> */
    public array $calls = [];

    protected function request(string $method, string $path, array $payload = []): array
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'payload' => $payload];

        return match ("{$method} {$path}") {
            'GET projects' => [
                ['id' => 3, 'name' => 'Switches'],
                ['id' => 4, 'name' => 'Routers'],
                ['id' => 9, 'name' => 'Unlisted'],
            ],
            'GET project/3/templates' => [
                ['id' => 1, 'name' => 'Backup Config', 'description' => 'Save running config', 'playbook' => 'backup.yml', 'type' => '', 'view_id' => 7, 'repository_id' => 1, 'inventory_id' => 2, 'environment_id' => 3, 'last_task' => ['status' => 'success']],
                [
                    'id' => 2,
                    'name' => 'Upgrade Switch OS',
                    'description' => 'Firmware upgrade',
                    'playbook' => 'upgrade.yml',
                    'type' => 'deploy',
                    'view_id' => 8,
                    'repository_id' => 1,
                    'inventory_id' => 2,
                    'environment_id' => 3,
                    'allow_override_branch_in_task' => true,
                    'task_params' => ['allow_override_limit' => true],
                    'survey_vars' => [
                        ['name' => 'target_version', 'title' => 'Target version', 'type' => 'string', 'required' => true],
                        ['name' => 'api_secret', 'title' => 'API secret', 'type' => 'secret', 'required' => false],
                    ],
                ],
                ['id' => 9, 'name' => 'Unlisted Secret Job', 'description' => '', 'playbook' => 'secret.yml', 'type' => ''],
            ],
            'GET project/3/tasks/last' => [
                ['id' => 101, 'template_id' => 1, 'status' => 'success', 'limit' => 'sw1.lan,sw2.lan', 'dry_run' => false, 'message' => '[LibreNMS:alice] group Core', 'created' => '2026-12-05T10:00:00Z'],
                ['id' => 102, 'template_id' => 2, 'status' => 'running', 'limit' => 'sw9.lan', 'dry_run' => true, 'diff' => true, 'tags' => 'upgrade', 'skip_tags' => 'reboot', 'git_branch' => 'release', 'environment' => '{"target_version":"7.17","api_secret":"TOPSECRET"}', 'message' => '[LibreNMS:bob] device sw9.lan', 'created' => '2026-12-05T11:00:00Z'],
            ],
            'POST project/3/tasks' => [
                'id' => 105,
                'template_id' => $payload['template_id'],
                'status' => 'waiting',
                'limit' => $payload['limit'],
                'dry_run' => $payload['dry_run'],
                'diff' => $payload['diff'] ?? false,
                'debug' => $payload['debug'],
                'message' => $payload['message'],
                'created' => '2026-12-05T12:00:00Z',
            ],
            'GET project/3/tasks/105' => [
                'id' => 105, 'template_id' => 2, 'status' => 'success', 'limit' => 'sw1.lan',
                'start' => '2026-12-05T12:00:01Z', 'end' => '2026-12-05T12:00:46Z',
            ],
            'GET project/3/tasks/105/output' => [
                ['time' => '2026-12-05T12:00:02Z', 'output' => "\x1B[32mPLAY [Upgrade]\x1B[0m"],
                ['time' => '2026-12-05T12:00:45Z', 'output' => 'ok=3 changed=1 failed=0'],
            ],
            'POST project/3/tasks/105/stop' => [],
            'DELETE project/3/tasks/105' => [],
            'POST project/3/templates/2/stop_all_tasks' => [],
            'GET project/3/schedules' => [
                ['id' => 11, 'template_id' => 1, 'name' => 'Nightly backup', 'cron_format' => '0 2 * * *', 'active' => true],
                ['id' => 12, 'template_id' => 9, 'name' => 'Hidden schedule', 'cron_format' => '0 3 * * *', 'active' => true],
            ],
            'PUT project/3/schedules/11/active' => ['active' => $payload['active']],
            'POST project/3/schedules' => ['id' => 15, 'template_id' => $payload['template_id'], 'name' => $payload['name'], 'cron_format' => $payload['cron_format'], 'active' => true],
            'DELETE project/3/schedules/15' => [],
            'GET project/3/repositories' => [['id' => 1, 'name' => 'Network Playbooks', 'git_url' => 'https://git.example/net.git', 'git_branch' => 'main']],
            'GET project/3/inventory' => [['id' => 2, 'name' => 'LibreNMS Dynamic', 'type' => 'file']],
            'GET project/3/environment' => [['id' => 3, 'name' => 'Prod Switches', 'json' => '{"secret":"must-not-leak"}']],
            'GET project/3/keys' => [['id' => 5, 'name' => 'Switch SSH Key', 'type' => 'ssh', 'ssh' => ['private_key' => 'SECRET-KEY']]],
            'GET project/3/integrations' => [['id' => 6, 'name' => 'GitHub Webhook', 'template_id' => 1]],
            'GET project/3/runners' => [['id' => 7, 'name' => 'dc1-runner', 'active' => true, 'state' => 'online', 'tag' => 'dc1', 'token' => 'MUST-NOT-LEAK']],
            'GET info' => ['version' => 'v2.12.14', 'ansible' => '2.17.5'],
            'GET project/3' => ['id' => 3, 'name' => 'Switches', 'alert' => true, 'max_parallel_tasks' => 2],
            'GET project/3/users' => [['id' => 1, 'name' => 'Alice', 'username' => 'alice', 'role' => 'owner']],
            'GET project/3/role' => ['role' => 'owner'],
            'GET project/3/secret_storages' => [['id' => 9, 'name' => 'Prod Vault', 'type' => 'vault', 'params' => ['token' => 'SECRET']]],
            'GET users' => [['id' => 1, 'name' => 'Alice', 'username' => 'alice', 'email' => 'alice@example.test', 'admin' => true], ['id' => 2, 'name' => 'Bob', 'username' => 'bob', 'email' => 'bob@example.test', 'admin' => false]],
            'GET user/tokens' => [['id' => 'tok_existing_123456', 'created' => '2026-12-01T00:00:00Z', 'expired' => false]],
            'GET project/3/views' => [
                ['id' => 8, 'title' => 'Upgrades', 'position' => 2],
                ['id' => 7, 'title' => 'Backups', 'position' => 1],
            ],
            'GET project/3/events' => [
                ['id' => 50, 'created' => '2026-12-05T12:10:00Z', 'username' => 'alice', 'object_type' => 'task', 'object_id' => 105, 'description' => 'Task #105 finished'],
            ],
            'GET project/3/templates/2/tasks' => [
                ['id' => 201, 'template_id' => 2, 'status' => 'success', 'limit' => 'sw1.lan', 'message' => 'OK', 'created' => '2026-12-05T11:30:00Z'],
            ],
            'GET project/3/backup' => ['meta' => ['name' => 'Switches'], 'templates' => []],
            default => throw new RuntimeException("Unexpected call: {$method} {$path}"),
        };
    }
}

$client = new FakeSemaphoreClient();
$service = new TaskService($client);

$projects = $service->projects();
assertOk(count($projects) === 2 && $projects[0]['name'] === 'Switches' && $projects[1]['name'] === 'Routers',
    'projects() lists only configured Semaphore projects with names');

$templates = $service->templates(3);
assertOk(count($templates) === 2 && $templates[0]['lastStatus'] === 'success'
    && count($templates[1]['surveyVars']) === 2 && $templates[1]['surveyVars'][0]['name'] === 'target_version',
    'templates() enforces allowlist and preserves survey_vars + lastStatus');

$recent = $service->recentTasks($templates, 40, 3);
assertOk(count($recent) === 2 && $recent[0]['template_name'] === 'Backup Config'
    && $recent[0]['url'] === 'https://semaphore.example.test/project/3/history?t=101'
    && $recent[1]['tags'] === 'upgrade' && $recent[1]['git_branch'] === 'release'
    && $recent[1]['survey'] === ['target_version' => '7.17'],
    'recentTasks() resolves template names, replay params, and omits secret survey vars');

$forSw1 = TaskService::tasksForDevice((object) ['hostname' => 'sw1.lan', 'ip' => '192.0.2.1'], $recent);
assertOk(count($forSw1) === 1 && $forSw1[0]['id'] === 101,
    'tasksForDevice() matches host inside comma-separated group limit');

$triggered = $service->trigger(
    2,
    ['sw1.lan', 'sw2.lan'],
    'alice',
    true,
    false,
    'Pre-check',
    'group Core',
    3,
    true,
    'upgrade,check',
    'reboot',
    'main',
    ['target_version' => '7.17', 'unknown_key' => 'ignored']
);
$lastPost = end($client->calls)['payload'];
assertOk($triggered['id'] === 105 && $triggered['diff'] === true
    && $lastPost['tags'] === 'upgrade,check' && $lastPost['skip_tags'] === 'reboot'
    && $lastPost['git_branch'] === 'main' && $lastPost['environment'] === '{"target_version":"7.17"}',
    'trigger() sends validated diff, tags, skip_tags, git_branch, and survey environment JSON');

try {
    $service->trigger(9, ['sw1.lan'], 'alice');
    assertOk(false, 'disallowed template ID must be rejected');
} catch (InvalidArgumentException) {
    assertOk(true, 'disallowed template ID rejected before API call');
}

$log = $service->taskWithOutput(105, 3);
assertOk($log['terminal'] === true && $log['task']['durationSeconds'] === 45
    && $log['lines'][0]['output'] === 'PLAY [Upgrade]'
    && str_contains($log['lines'][0]['raw'], "\x1B[32m"),
    'taskWithOutput() returns both ANSI-preserved raw and plain output');

$schedules = $service->schedules($templates, 3);
assertOk(count($schedules) === 1 && $schedules[0]['name'] === 'Nightly backup'
    && $schedules[0]['cron'] === '0 2 * * *' && $schedules[0]['cron_summary'] === 'Daily at 02:00 UTC',
    'schedules() filters to allowlisted templates and computes human-readable cron summaries');

$service->setScheduleActive(11, false, 3);
assertOk(end($client->calls)['path'] === 'project/3/schedules/11/active' && end($client->calls)['payload'] === ['active' => false],
    'setScheduleActive() pauses schedule via Semaphore API');

$createdSched = $service->createSchedule(1, 'Weekly audit', '0 3 * * 0', true, 3);
assertOk($createdSched['id'] === 15 && $createdSched['cron'] === '0 3 * * 0' && $createdSched['template_name'] === 'Backup Config',
    'createSchedule() creates validated Semaphore schedule');

try {
    $service->createSchedule(2, 'Auto upgrade', '0 4 * * 0', true, 3);
    assertOk(false, 'disruptive template schedule must be blocked by default');
} catch (InvalidArgumentException) {
    assertOk(true, 'createSchedule() blocks disruptive/upgrade template by default');
}

$service->deleteSchedule(15, 3);
assertOk(end($client->calls)['method'] === 'DELETE' && end($client->calls)['path'] === 'project/3/schedules/15',
    'deleteSchedule() deletes schedule via Semaphore API');

// #2: default projectInfo() omits sensitive admin fields (secretStorages, allUsers, apiTokens)
$infoPublic = $service->projectInfo(3);
assertOk($infoPublic['secretStorages'] === []
    && $infoPublic['allUsers'] === []
    && $infoPublic['apiTokens'] === [],
    'projectInfo() omits secretStorages, allUsers, and apiTokens by default (#2)');

$info = $service->projectInfo(3, true);
assertOk(count($info['repositories']) === 1 && $info['repositories'][0]['git_branch'] === 'main'
    && count($info['inventories']) === 1 && $info['inventories'][0]['type'] === 'file'
    && count($info['environments']) === 1 && ! array_key_exists('json', $info['environments'][0])
    && count($info['keys']) === 1 && $info['keys'][0]['type'] === 'ssh' && ! array_key_exists('ssh', $info['keys'][0])
    && count($info['integrations']) === 1 && $info['integrations'][0]['template_id'] === 1
    && count($info['runners']) === 1 && $info['runners'][0]['state'] === 'online' && ! array_key_exists('token', $info['runners'][0])
    && ($info['system']['version'] ?? '') === 'v2.12.14'
    && ($info['project']['max_parallel_tasks'] ?? 0) === 2
    && count($info['users']) === 1 && $info['currentRole'] === 'owner'
    && count($info['secretStorages']) === 1 && ! array_key_exists('params', $info['secretStorages'][0])
    && count($info['allUsers']) === 2 && $info['allUsers'][1]['username'] === 'bob'
    && count($info['apiTokens']) === 1 && $info['apiTokens'][0]['id'] === 'tok_existing_123456',
    'projectInfo(proj, true) returns full metadata, secret storages, global users, and API tokens only when explicitly requested for plugin.admin');

$views = $service->views(3);
assertOk(count($views) === 2 && $views[0]['title'] === 'Backups' && $views[1]['title'] === 'Upgrades',
    'views() returns Semaphore Views sorted by position');

$events = $service->events(40, 3);
assertOk(count($events) === 1 && $events[0]['username'] === 'alice' && $events[0]['object_type'] === 'task',
    'events() returns Semaphore project audit events');

$tplTasks = $service->templateTasks(2, 15, 3);
assertOk(count($tplTasks) === 1 && $tplTasks[0]['id'] === 201,
    'templateTasks() returns recent tasks for allowlisted template');

try {
    $service->templateTasks(9, 15, 3);
    assertOk(false, 'disallowed templateTasks() must be rejected');
} catch (InvalidArgumentException) {
    assertOk(true, 'disallowed templateTasks() rejected before API call');
}

$backup = $service->projectBackup(3);
assertOk(($backup['meta']['name'] ?? '') === 'Switches',
    'projectBackup() returns Semaphore project backup snapshot');

$stats = TaskService::computeStats([
    ['status' => 'success'],
    ['status' => 'success'],
    ['status' => 'error'],
    ['status' => 'running'],
], [
    ['active' => true],
    ['active' => false],
]);
assertOk($stats['total'] === 4 && $stats['success'] === 2 && $stats['failed'] === 1
    && $stats['running'] === 1 && $stats['successRate'] === 66.7
    && $stats['activeSchedules'] === 1 && $stats['totalSchedules'] === 2,
    'computeStats() calculates recent runs, success rate, failed, running, and active schedules');

$service->stopTask(105, 3);
assertOk(end($client->calls)['path'] === 'project/3/tasks/105/stop',
    'stopTask() posts to Semaphore stop endpoint');

$service->deleteTask(105, 3);
assertOk(end($client->calls)['method'] === 'DELETE' && end($client->calls)['path'] === 'project/3/tasks/105',
    'deleteTask() deletes task from Semaphore history');

$service->stopTemplateTasks(2, 3);
assertOk(end($client->calls)['method'] === 'POST' && end($client->calls)['path'] === 'project/3/templates/2/stop_all_tasks',
    'stopTemplateTasks() posts to Semaphore stop_all_tasks endpoint');

// 2.16 Incremental cursor-based taskWithOutput()
$deltaOut = $service->taskWithOutput(105, 3, 1);
assertOk($deltaOut['incremental'] === true && count($deltaOut['lines']) === 1
    && $deltaOut['lines'][0]['output'] === 'ok=3 changed=1 failed=0'
    && $deltaOut['nextCursor'] === 2 && $deltaOut['totalLines'] === 2,
    '2.16 taskWithOutput() returns only incremental delta lines after cursor');

// 2.17 Degraded API warnings recorded instead of silently looking like empty data
$degradedClient = new class extends SemaphoreClient {
    public function __construct() {}
    public function get(string $path, array $query = []): array
    {
        throw new SemaphoreHttpException('Unauthorized', 401);
    }
};
$degradedSvc = new TaskService($degradedClient);
$emptyScheds = $degradedSvc->schedules([], 3);
assertOk($emptyScheds === [] && isset($degradedSvc->warnings()['schedules'])
    && str_contains($degradedSvc->warnings()['schedules'], 'HTTP 401'),
    '2.17 schedules() records degraded HTTP 401 warning instead of silently returning empty array');

// 2.18 trigger() enforces allow_override_branch_in_task and SEMAPHORE_ALLOWED_GIT_REFS
try {
    $service->trigger(1, ['sw1.lan'], 'alice', false, false, null, null, 3, false, null, null, 'main');
    assertOk(false, '2.18 template without allow_override_branch_in_task must reject git_branch override');
} catch (InvalidArgumentException) {
    assertOk(true, '2.18 trigger() rejects git_branch override when template disallows branch overrides');
}

$GLOBALS['sem_cfg']['semaphore.allowed_git_refs'] = 'release/*,v*,sha';
try {
    $service->trigger(2, ['sw1.lan'], 'alice', false, false, null, null, 3, false, null, null, 'feature/hack', ['target_version' => '7.17']);
    assertOk(false, '2.18 unapproved git branch must be rejected by SEMAPHORE_ALLOWED_GIT_REFS');
} catch (InvalidArgumentException) {
    assertOk(true, '2.18 trigger() rejects git_branch outside SEMAPHORE_ALLOWED_GIT_REFS');
}
$pinned = $service->trigger(2, ['sw1.lan'], 'alice', false, false, null, null, 3, false, null, null, 'deadbeef1234', ['target_version' => '7.17']);
assertOk($pinned['id'] === 105, '2.18 trigger() permits pinned commit SHA when sha is in SEMAPHORE_ALLOWED_GIT_REFS');
$GLOBALS['sem_cfg']['semaphore.allowed_git_refs'] = '';

echo "All TaskService v0.15.0 tests passed.\n";
