<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Full Semaphore UI Project & Resource CRUD service (Templates, Views,
 * Repositories, Inventories, Variable Groups, and Key Store entries).
 *
 * All write operations require read-write/admin RBAC at the controller layer
 * and never echo secret payloads (SSH keys, passwords, env JSON) back.
 */
final class ProjectManagementService
{
    public function __construct(
        private readonly SemaphoreClient $client,
        private readonly TaskService $tasks,
    ) {
    }

    /**
     * Create a new Semaphore Task Template.
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createTemplate(array $input, ?int $projectId = null): array
    {
        $proj = $this->tasks->resolveProjectId($projectId);
        $payload = $this->buildTemplatePayload($input, $proj);
        $created = $this->client->post("project/{$proj}/templates", $payload);
        $this->bustTemplateCache($proj);

        return [
            'id' => (int) ($created['id'] ?? 0),
            'project_id' => $proj,
            'name' => (string) ($created['name'] ?? $payload['name']),
            'playbook' => (string) ($created['playbook'] ?? $payload['playbook']),
        ];
    }

    /**
     * Update an existing Semaphore Task Template.
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function updateTemplate(int $templateId, array $input, ?int $projectId = null): array
    {
        if ($templateId <= 0 || ! SemaphorePolicy::isTemplateAllowed($templateId)) {
            throw new InvalidArgumentException('Selected template is not allowed.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $payload = $this->buildTemplatePayload($input, $proj);
        $payload['id'] = $templateId;
        $this->client->put("project/{$proj}/templates/{$templateId}", $payload);
        $this->bustTemplateCache($proj);

        return [
            'id' => $templateId,
            'project_id' => $proj,
            'name' => $payload['name'],
            'playbook' => $payload['playbook'],
        ];
    }

    public function deleteTemplate(int $templateId, ?int $projectId = null): void
    {
        if ($templateId <= 0 || ! SemaphorePolicy::isTemplateAllowed($templateId)) {
            throw new InvalidArgumentException('Selected template is not allowed.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/templates/{$templateId}");
        $this->bustTemplateCache($proj);
    }

    /** @return array{id:int,title:string,position:int} */
    public function createView(string $title, int $position = 0, ?int $projectId = null): array
    {
        $cleanTitle = $this->requireName($title, 'View title', 80);
        $proj = $this->tasks->resolveProjectId($projectId);
        $created = $this->client->post("project/{$proj}/views", [
            'project_id' => $proj,
            'title' => $cleanTitle,
            'position' => max(0, min(999, $position)),
        ]);

        return [
            'id' => (int) ($created['id'] ?? 0),
            'title' => (string) ($created['title'] ?? $cleanTitle),
            'position' => (int) ($created['position'] ?? $position),
        ];
    }

    public function deleteView(int $viewId, ?int $projectId = null): void
    {
        if ($viewId <= 0) {
            throw new InvalidArgumentException('Invalid view ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/views/{$viewId}");
    }

    /**
     * @param array<string,mixed> $input
     * @return array{id:int,name:string,git_url:string,git_branch:string}
     */
    public function createRepository(array $input, ?int $projectId = null): array
    {
        $proj = $this->tasks->resolveProjectId($projectId);
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Repository name', 100);
        $gitUrl = trim((string) ($input['git_url'] ?? ''));
        if ($gitUrl === '' || strlen($gitUrl) > 300 || preg_match('/[\x00-\x1F\x7F\s]/', $gitUrl)) {
            throw new InvalidArgumentException('Valid Git URL or repository path is required.');
        }
        $branch = SemaphorePolicy::validateGitBranch((string) ($input['git_branch'] ?? 'main'));
        $sshKeyId = (int) ($input['ssh_key_id'] ?? 0);
        if ($sshKeyId <= 0) {
            throw new InvalidArgumentException('Select an Access Key from the Key Store for this repository.');
        }

        $created = $this->client->post("project/{$proj}/repositories", [
            'project_id' => $proj,
            'name' => $name,
            'git_url' => $gitUrl,
            'git_branch' => $branch !== '' ? $branch : 'main',
            'ssh_key_id' => $sshKeyId,
        ]);

        return [
            'id' => (int) ($created['id'] ?? 0),
            'name' => (string) ($created['name'] ?? $name),
            'git_url' => (string) ($created['git_url'] ?? $gitUrl),
            'git_branch' => (string) ($created['git_branch'] ?? ($branch !== '' ? $branch : 'main')),
        ];
    }

    public function deleteRepository(int $repoId, ?int $projectId = null): void
    {
        if ($repoId <= 0) {
            throw new InvalidArgumentException('Invalid repository ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/repositories/{$repoId}");
    }

    /**
     * @param array<string,mixed> $input
     * @return array{id:int,name:string,type:string}
     */
    public function createInventory(array $input, ?int $projectId = null): array
    {
        $proj = $this->tasks->resolveProjectId($projectId);
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Inventory name', 100);
        $type = strtolower(trim((string) ($input['type'] ?? 'static')));
        if (! in_array($type, ['static', 'static-yaml', 'file'], true)) {
            throw new InvalidArgumentException('Inventory type must be static, static-yaml, or file.');
        }
        $inventoryContent = trim((string) ($input['inventory'] ?? ''));
        if ($inventoryContent === '' || strlen($inventoryContent) > 65000) {
            throw new InvalidArgumentException('Inventory content or file path is required.');
        }
        $sshKeyId = (int) ($input['ssh_key_id'] ?? 0);
        if ($sshKeyId <= 0) {
            throw new InvalidArgumentException('Select an SSH / Access Key from the Key Store for this inventory.');
        }

        $payload = [
            'project_id' => $proj,
            'name' => $name,
            'type' => $type,
            'inventory' => $inventoryContent,
            'ssh_key_id' => $sshKeyId,
        ];
        $becomeKeyId = (int) ($input['become_key_id'] ?? 0);
        if ($becomeKeyId > 0) {
            $payload['become_key_id'] = $becomeKeyId;
        }
        $repoId = (int) ($input['repository_id'] ?? 0);
        if ($repoId > 0) {
            $payload['repository_id'] = $repoId;
        }

        $created = $this->client->post("project/{$proj}/inventory", $payload);

        return [
            'id' => (int) ($created['id'] ?? 0),
            'name' => (string) ($created['name'] ?? $name),
            'type' => (string) ($created['type'] ?? $type),
        ];
    }

    public function deleteInventory(int $inventoryId, ?int $projectId = null): void
    {
        if ($inventoryId <= 0) {
            throw new InvalidArgumentException('Invalid inventory ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/inventory/{$inventoryId}");
    }

    /**
     * Create a Variable Group (Environment). Write-only: never returns the JSON payload.
     * @param array<string,mixed> $input
     * @return array{id:int,name:string}
     */
    public function createEnvironment(array $input, ?int $projectId = null): array
    {
        $proj = $this->tasks->resolveProjectId($projectId);
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Variable group name', 100);
        $jsonStr = trim((string) ($input['json'] ?? '{}'));
        $envStr = trim((string) ($input['env'] ?? '{}'));
        if ($jsonStr === '') {
            $jsonStr = '{}';
        }
        if ($envStr === '') {
            $envStr = '{}';
        }
        $decodedJson = json_decode($jsonStr, true);
        if (! is_array($decodedJson)) {
            throw new InvalidArgumentException('Extra variables must be valid JSON (e.g. {"ansible_network_os":"routeros"}).');
        }
        $decodedEnv = json_decode($envStr, true);
        if (! is_array($decodedEnv)) {
            throw new InvalidArgumentException('Environment variables must be valid JSON (e.g. {}).');
        }

        $created = $this->client->post("project/{$proj}/environment", [
            'project_id' => $proj,
            'name' => $name,
            'json' => $jsonStr,
            'env' => $envStr,
        ]);

        return [
            'id' => (int) ($created['id'] ?? 0),
            'name' => (string) ($created['name'] ?? $name),
        ];
    }

    public function deleteEnvironment(int $envId, ?int $projectId = null): void
    {
        if ($envId <= 0) {
            throw new InvalidArgumentException('Invalid variable group ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/environment/{$envId}");
    }

    /**
     * Create a Key Store entry (write-only — credentials are sent to Semaphore and never returned).
     * @param array<string,mixed> $input
     * @return array{id:int,name:string,type:string}
     */
    public function createKey(array $input, ?int $projectId = null): array
    {
        $proj = $this->tasks->resolveProjectId($projectId);
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Key name', 100);
        $type = strtolower(trim((string) ($input['type'] ?? 'none')));
        if (! in_array($type, ['none', 'login_password', 'ssh'], true)) {
            throw new InvalidArgumentException('Key type must be none, login_password, or ssh.');
        }

        $payload = [
            'project_id' => $proj,
            'name' => $name,
            'type' => $type,
        ];
        if ($type === 'login_password') {
            $login = trim((string) ($input['login'] ?? ''));
            $password = (string) ($input['password'] ?? '');
            if ($login === '' && $password === '') {
                throw new InvalidArgumentException('Username or password is required for login_password keys.');
            }
            $payload['login_password'] = ['login' => $login, 'password' => $password];
        } elseif ($type === 'ssh') {
            $login = trim((string) ($input['login'] ?? ''));
            $privateKey = trim((string) ($input['private_key'] ?? ''));
            $passphrase = (string) ($input['passphrase'] ?? '');
            if ($privateKey === '') {
                throw new InvalidArgumentException('Private key is required for SSH keys.');
            }
            $payload['ssh'] = [
                'login' => $login,
                'private_key' => $privateKey,
                'passphrase' => $passphrase,
            ];
        }

        $created = $this->client->post("project/{$proj}/keys", $payload);

        return [
            'id' => (int) ($created['id'] ?? 0),
            'name' => (string) ($created['name'] ?? $name),
            'type' => (string) ($created['type'] ?? $type),
        ];
    }

    public function deleteKey(int $keyId, ?int $projectId = null): void
    {
        if ($keyId <= 0) {
            throw new InvalidArgumentException('Invalid key ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/keys/{$keyId}");
    }

    /**
     * Update an existing Semaphore Repository (name, Git URL, branch, key).
     * @param array<string,mixed> $input
     * @return array{id:int,name:string,git_url:string,git_branch:string}
     */
    public function updateRepository(int $repoId, array $input, ?int $projectId = null): array
    {
        if ($repoId <= 0) {
            throw new InvalidArgumentException('Invalid repository ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Repository name', 100);
        $gitUrl = trim((string) ($input['git_url'] ?? ''));
        if ($gitUrl === '' || strlen($gitUrl) > 300 || preg_match('/[\x00-\x1F\x7F\s]/', $gitUrl)) {
            throw new InvalidArgumentException('Valid Git URL or repository path is required.');
        }
        $branch = SemaphorePolicy::validateGitBranch((string) ($input['git_branch'] ?? 'main'));
        $sshKeyId = (int) ($input['ssh_key_id'] ?? 0);
        if ($sshKeyId <= 0) {
            throw new InvalidArgumentException('Select an Access Key from the Key Store.');
        }

        $this->client->put("project/{$proj}/repositories/{$repoId}", [
            'id' => $repoId,
            'project_id' => $proj,
            'name' => $name,
            'git_url' => $gitUrl,
            'git_branch' => $branch !== '' ? $branch : 'main',
            'ssh_key_id' => $sshKeyId,
        ]);

        return [
            'id' => $repoId,
            'name' => $name,
            'git_url' => $gitUrl,
            'git_branch' => $branch !== '' ? $branch : 'main',
        ];
    }

    /**
     * Update an existing Semaphore Inventory.
     * @param array<string,mixed> $input
     * @return array{id:int,name:string,type:string}
     */
    public function updateInventory(int $inventoryId, array $input, ?int $projectId = null): array
    {
        if ($inventoryId <= 0) {
            throw new InvalidArgumentException('Invalid inventory ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Inventory name', 100);
        $type = strtolower(trim((string) ($input['type'] ?? 'static')));
        if (! in_array($type, ['static', 'static-yaml', 'file'], true)) {
            throw new InvalidArgumentException('Inventory type must be static, static-yaml, or file.');
        }
        $inventoryContent = trim((string) ($input['inventory'] ?? ''));
        if ($inventoryContent === '' || strlen($inventoryContent) > 65000) {
            throw new InvalidArgumentException('Inventory content or file path is required.');
        }
        $sshKeyId = (int) ($input['ssh_key_id'] ?? 0);
        if ($sshKeyId <= 0) {
            throw new InvalidArgumentException('Select an SSH / Access Key from the Key Store.');
        }

        $this->client->put("project/{$proj}/inventory/{$inventoryId}", [
            'id' => $inventoryId,
            'project_id' => $proj,
            'name' => $name,
            'type' => $type,
            'inventory' => $inventoryContent,
            'ssh_key_id' => $sshKeyId,
        ]);

        return ['id' => $inventoryId, 'name' => $name, 'type' => $type];
    }

    /**
     * Update an existing Variable Group (write-only JSON).
     * @param array<string,mixed> $input
     * @return array{id:int,name:string}
     */
    public function updateEnvironment(int $envId, array $input, ?int $projectId = null): array
    {
        if ($envId <= 0) {
            throw new InvalidArgumentException('Invalid variable group ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Variable group name', 100);
        $jsonStr = trim((string) ($input['json'] ?? '{}')) ?: '{}';
        $envStr = trim((string) ($input['env'] ?? '{}')) ?: '{}';
        if (! is_array(json_decode($jsonStr, true))) {
            throw new InvalidArgumentException('Extra variables must be valid JSON.');
        }
        if (! is_array(json_decode($envStr, true))) {
            throw new InvalidArgumentException('Environment variables must be valid JSON.');
        }

        $this->client->put("project/{$proj}/environment/{$envId}", [
            'id' => $envId,
            'project_id' => $proj,
            'name' => $name,
            'json' => $jsonStr,
            'env' => $envStr,
        ]);

        return ['id' => $envId, 'name' => $name];
    }

    /**
     * Create a Semaphore Webhook Integration.
     * @param array<string,mixed> $input
     * @return array{id:int,name:string,template_id:int}
     */
    public function createIntegration(array $input, ?int $projectId = null): array
    {
        $proj = $this->tasks->resolveProjectId($projectId);
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Integration name', 100);
        $tplId = (int) ($input['template_id'] ?? 0);
        if ($tplId <= 0 || ! SemaphorePolicy::isTemplateAllowed($tplId)) {
            throw new InvalidArgumentException('Select an allowlisted Task Template for this integration.');
        }

        $created = $this->client->post("project/{$proj}/integrations", [
            'project_id' => $proj,
            'name' => $name,
            'template_id' => $tplId,
        ]);

        return [
            'id' => (int) ($created['id'] ?? 0),
            'name' => (string) ($created['name'] ?? $name),
            'template_id' => (int) ($created['template_id'] ?? $tplId),
        ];
    }

    public function deleteIntegration(int $integrationId, ?int $projectId = null): void
    {
        if ($integrationId <= 0) {
            throw new InvalidArgumentException('Invalid integration ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/integrations/{$integrationId}");
    }

    /**
     * Update Semaphore project settings (name, max_parallel_tasks, alert toggle/chat).
     * @param array<string,mixed> $input
     * @return array{id:int,name:string,max_parallel_tasks:int,alert:bool}
     */
    public function updateProject(array $input, ?int $projectId = null): array
    {
        $proj = $this->tasks->resolveProjectId($projectId);
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Project name', 100);
        $maxParallel = max(0, min(100, (int) ($input['max_parallel_tasks'] ?? 0)));
        $alert = ! empty($input['alert']);
        $alertChat = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', (string) ($input['alert_chat'] ?? '')));

        $payload = [
            'id' => $proj,
            'name' => $name,
            'alert' => $alert,
            'max_parallel_tasks' => $maxParallel,
        ];
        if ($alertChat !== '') {
            $payload['alert_chat'] = $alertChat;
        }
        $this->client->put("project/{$proj}", $payload);

        return [
            'id' => $proj,
            'name' => $name,
            'max_parallel_tasks' => $maxParallel,
            'alert' => $alert,
        ];
    }

    /**
     * Create a new Semaphore project.
     * @param array<string,mixed> $input
     * @return array{id:int,name:string}
     */
    public function createProject(array $input): array
    {
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Project name', 100);
        $maxParallel = max(0, min(100, (int) ($input['max_parallel_tasks'] ?? 0)));
        $created = $this->client->post('projects', [
            'name' => $name,
            'alert' => ! empty($input['alert']),
            'max_parallel_tasks' => $maxParallel,
        ]);

        return [
            'id' => (int) ($created['id'] ?? 0),
            'name' => (string) ($created['name'] ?? $name),
        ];
    }

    /**
     * Restore a Semaphore project from a Backup JSON string.
     * @return array{id:int,name:string}
     */
    public function restoreProject(string $backupJson): array
    {
        $raw = trim($backupJson);
        if ($raw === '' || strlen($raw) > 2_000_000) {
            throw new InvalidArgumentException('Backup JSON is required (maximum 2 MB).');
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! isset($decoded['meta'])) {
            throw new InvalidArgumentException('Invalid Semaphore backup JSON (missing top-level "meta" object).');
        }
        $created = $this->client->post('projects/restore', $decoded);

        return [
            'id' => (int) ($created['id'] ?? 0),
            'name' => (string) ($created['name'] ?? ($decoded['meta']['name'] ?? 'Restored Project')),
        ];
    }

    /** Link a Semaphore user to the project with a validated role. */
    public function addProjectUser(int $userId, string $role, ?int $projectId = null): void
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Valid Semaphore User ID is required.');
        }
        $cleanRole = $this->validateProjectRole($role);
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->post("project/{$proj}/users", [
            'user_id' => $userId,
            'role' => $cleanRole,
        ]);
    }

    public function updateProjectUserRole(int $userId, string $role, ?int $projectId = null): void
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Invalid Semaphore User ID.');
        }
        $cleanRole = $this->validateProjectRole($role);
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->put("project/{$proj}/users/{$userId}", ['role' => $cleanRole]);
    }

    public function removeProjectUser(int $userId, ?int $projectId = null): void
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Invalid Semaphore User ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/users/{$userId}");
    }

    /**
     * Create or overwrite a Semaphore static inventory generated from LibreNMS devices.
     * @return array{id:int,name:string,action:string,hostCount:int}
     */
    public function syncStaticInventory(string $name, string $ini, int $hostCount, int $sshKeyId, int $existingInventoryId = 0, ?int $projectId = null): array
    {
        if ($hostCount <= 0) {
            throw new InvalidArgumentException('No authorized LibreNMS devices with valid hostnames to sync.');
        }
        $input = ['name' => $name, 'type' => 'static', 'inventory' => $ini, 'ssh_key_id' => $sshKeyId];
        if ($existingInventoryId > 0) {
            $res = $this->updateInventory($existingInventoryId, $input, $projectId);

            return ['id' => $res['id'], 'name' => $res['name'], 'action' => 'updated', 'hostCount' => $hostCount];
        }
        $res = $this->createInventory($input, $projectId);

        return ['id' => $res['id'], 'name' => $res['name'], 'action' => 'created', 'hostCount' => $hostCount];
    }

    /**
     * Fetch aliases, matchers, and extracted values for a Semaphore Webhook Integration.
     * @return array{aliases:list<array{id:int,alias:string,url:string}>,matchers:list<array<string,mixed>>,values:list<array<string,mixed>>}
     */
    public function integrationDetails(int $integrationId, ?int $projectId = null): array
    {
        if ($integrationId <= 0) {
            throw new InvalidArgumentException('Invalid integration ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $safeGet = function (string $path): array {
            try {
                return $this->client->get($path);
            } catch (\Throwable) {
                return [];
            }
        };
        $base = rtrim((string) config('semaphore.url', ''), '/');

        $aliases = [];
        foreach ($safeGet("project/{$proj}/integrations/{$integrationId}/aliases") as $a) {
            if (! is_array($a)) { continue; }
            $alias = trim((string) ($a['alias'] ?? ''));
            $aliases[] = [
                'id' => (int) ($a['id'] ?? 0),
                'alias' => $alias,
                'url' => ($base !== '' && $alias !== '') ? "{$base}/api/integrations/{$alias}" : $alias,
            ];
        }

        $matchers = [];
        foreach ($safeGet("project/{$proj}/integrations/{$integrationId}/matchers") as $m) {
            if (! is_array($m)) { continue; }
            $matchers[] = [
                'id' => (int) ($m['id'] ?? 0),
                'name' => trim((string) ($m['name'] ?? '')),
                'match_type' => trim((string) ($m['match_type'] ?? '')),
                'method' => trim((string) ($m['method'] ?? '')),
                'body_data_type' => trim((string) ($m['body_data_type'] ?? '')),
                'key' => trim((string) ($m['key'] ?? '')),
                'value' => trim((string) ($m['value'] ?? '')),
            ];
        }

        $values = [];
        foreach ($safeGet("project/{$proj}/integrations/{$integrationId}/values") as $v) {
            if (! is_array($v)) { continue; }
            $values[] = [
                'id' => (int) ($v['id'] ?? 0),
                'name' => trim((string) ($v['name'] ?? '')),
                'value_source' => trim((string) ($v['value_source'] ?? '')),
                'body_data_type' => trim((string) ($v['body_data_type'] ?? '')),
                'key' => trim((string) ($v['key'] ?? '')),
                'variable' => trim((string) ($v['variable'] ?? '')),
                'variable_type' => trim((string) ($v['variable_type'] ?? '')),
            ];
        }

        return ['aliases' => $aliases, 'matchers' => $matchers, 'values' => $values];
    }

    /** @return array{id:int,alias:string,url:string} */
    public function createIntegrationAlias(int $integrationId, ?int $projectId = null): array
    {
        if ($integrationId <= 0) {
            throw new InvalidArgumentException('Invalid integration ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $created = $this->client->post("project/{$proj}/integrations/{$integrationId}/aliases", []);
        $alias = trim((string) ($created['alias'] ?? ''));
        $base = rtrim((string) config('semaphore.url', ''), '/');

        return [
            'id' => (int) ($created['id'] ?? 0),
            'alias' => $alias,
            'url' => ($base !== '' && $alias !== '') ? "{$base}/api/integrations/{$alias}" : $alias,
        ];
    }

    public function deleteIntegrationAlias(int $integrationId, int $aliasId, ?int $projectId = null): void
    {
        if ($integrationId <= 0 || $aliasId <= 0) {
            throw new InvalidArgumentException('Invalid integration or alias ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/integrations/{$integrationId}/aliases/{$aliasId}");
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createIntegrationMatcher(int $integrationId, array $input, ?int $projectId = null): array
    {
        if ($integrationId <= 0) {
            throw new InvalidArgumentException('Invalid integration ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Matcher name', 100);
        $matchType = strtolower(trim((string) ($input['match_type'] ?? 'body')));
        if (! in_array($matchType, ['body', 'header'], true)) {
            throw new InvalidArgumentException('Match type must be body or header.');
        }
        $method = strtolower(trim((string) ($input['method'] ?? 'equals')));
        if (! in_array($method, ['equals', 'unequals', 'contains'], true)) {
            throw new InvalidArgumentException('Matcher method must be equals, unequals, or contains.');
        }
        $bodyType = strtolower(trim((string) ($input['body_data_type'] ?? 'json')));
        if (! in_array($bodyType, ['json', 'string'], true)) {
            $bodyType = 'json';
        }
        $key = $this->requireName((string) ($input['key'] ?? ''), 'Matcher key', 150);
        $value = trim((string) ($input['value'] ?? ''));

        $payload = [
            'integration_id' => $integrationId,
            'name' => $name,
            'match_type' => $matchType,
            'method' => $method,
            'body_data_type' => $bodyType,
            'key' => $key,
            'value' => $value,
        ];
        $created = $this->client->post("project/{$proj}/integrations/{$integrationId}/matchers", $payload);

        return ['id' => (int) ($created['id'] ?? 0)] + $payload;
    }

    public function deleteIntegrationMatcher(int $integrationId, int $matcherId, ?int $projectId = null): void
    {
        if ($integrationId <= 0 || $matcherId <= 0) {
            throw new InvalidArgumentException('Invalid integration or matcher ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/integrations/{$integrationId}/matchers/{$matcherId}");
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createIntegrationExtractValue(int $integrationId, array $input, ?int $projectId = null): array
    {
        if ($integrationId <= 0) {
            throw new InvalidArgumentException('Invalid integration ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Extractor name', 100);
        $source = strtolower(trim((string) ($input['value_source'] ?? 'body')));
        if (! in_array($source, ['body', 'header'], true)) {
            throw new InvalidArgumentException('Value source must be body or header.');
        }
        $bodyType = strtolower(trim((string) ($input['body_data_type'] ?? 'json')));
        if (! in_array($bodyType, ['json', 'string'], true)) {
            $bodyType = 'json';
        }
        $key = $this->requireName((string) ($input['key'] ?? ''), 'Payload key', 150);
        $variable = trim((string) ($input['variable'] ?? ''));
        if (! preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $variable)) {
            throw new InvalidArgumentException('Target variable name must be a valid identifier (e.g. target_host).');
        }
        $varType = strtolower(trim((string) ($input['variable_type'] ?? 'environment')));
        if (! in_array($varType, ['environment', 'task'], true)) {
            $varType = 'environment';
        }

        $payload = [
            'integration_id' => $integrationId,
            'name' => $name,
            'value_source' => $source,
            'body_data_type' => $bodyType,
            'key' => $key,
            'variable' => $variable,
            'variable_type' => $varType,
        ];
        $created = $this->client->post("project/{$proj}/integrations/{$integrationId}/values", $payload);

        return ['id' => (int) ($created['id'] ?? 0)] + $payload;
    }

    public function deleteIntegrationExtractValue(int $integrationId, int $valueId, ?int $projectId = null): void
    {
        if ($integrationId <= 0 || $valueId <= 0) {
            throw new InvalidArgumentException('Invalid integration or value ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/integrations/{$integrationId}/values/{$valueId}");
    }

    /** Pause or resume a remote Semaphore project runner. */
    public function setRunnerActive(int $runnerId, bool $active, ?int $projectId = null): void
    {
        if ($runnerId <= 0) {
            throw new InvalidArgumentException('Invalid runner ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->put("project/{$proj}/runners/{$runnerId}/active", ['active' => $active]);
    }

    /** Remove a remote Semaphore project runner. */
    public function deleteRunner(int $runnerId, ?int $projectId = null): void
    {
        if ($runnerId <= 0) {
            throw new InvalidArgumentException('Invalid runner ID.');
        }
        $proj = $this->tasks->resolveProjectId($projectId);
        $this->client->delete("project/{$proj}/runners/{$runnerId}");
    }

    /**
     * Create a global Semaphore user (write-only password — never echoed back).
     * @param array<string,mixed> $input
     * @return array{id:int,name:string,username:string,email:string,admin:bool}
     */
    public function createGlobalUser(array $input): array
    {
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Full name', 100);
        $username = trim((string) ($input['username'] ?? ''));
        if (! preg_match('/\A[A-Za-z0-9._-]{2,64}\z/', $username)) {
            throw new InvalidArgumentException('Username must be 2–64 characters (letters, digits, ., _, -).');
        }
        $email = trim((string) ($input['email'] ?? ''));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid email address is required.');
        }
        $password = (string) ($input['password'] ?? '');
        if (strlen($password) < 8 || strlen($password) > 128) {
            throw new InvalidArgumentException('Password must be 8–128 characters.');
        }

        $created = $this->client->post('users', [
            'name' => $name,
            'username' => $username,
            'email' => $email,
            'password' => $password,
            'admin' => ! empty($input['admin']),
            'alert' => ! empty($input['alert']),
        ]);

        return [
            'id' => (int) ($created['id'] ?? 0),
            'name' => (string) ($created['name'] ?? $name),
            'username' => (string) ($created['username'] ?? $username),
            'email' => (string) ($created['email'] ?? $email),
            'admin' => ! empty($created['admin']),
        ];
    }

    public function deleteGlobalUser(int $userId): void
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Invalid Semaphore user ID.');
        }
        $this->client->delete("users/{$userId}");
    }

    /**
     * Generate a new Semaphore API token for the authenticated user (returned once).
     * @return array{id:string,created:string}
     */
    public function createApiToken(): array
    {
        $created = $this->client->post('user/tokens', []);

        return [
            'id' => trim((string) ($created['id'] ?? '')),
            'created' => trim((string) ($created['created'] ?? '')),
        ];
    }

    public function revokeApiToken(string $tokenId): void
    {
        $clean = trim($tokenId);
        if ($clean === '' || strlen($clean) > 128 || ! preg_match('/\A[A-Za-z0-9._=+\/-]+\z/', $clean)) {
            throw new InvalidArgumentException('Invalid API token ID.');
        }
        $this->client->delete('user/tokens/'.rawurlencode($clean));
    }

    private function validateProjectRole(string $role): string
    {
        $r = strtolower(trim($role));
        if (! in_array($r, ['owner', 'manager', 'task_runner', 'guest'], true)) {
            throw new InvalidArgumentException('Role must be owner, manager, task_runner, or guest.');
        }

        return $r;
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function buildTemplatePayload(array $input, int $proj): array
    {
        $name = $this->requireName((string) ($input['name'] ?? ''), 'Template name', 120);
        $playbook = trim((string) ($input['playbook'] ?? ''));
        if ($playbook === '' || strlen($playbook) > 200 || str_contains($playbook, '..')
            || ! preg_match('/\A[A-Za-z0-9._\/-]+\z/', $playbook)) {
            throw new InvalidArgumentException('Playbook path must be a valid relative filename (e.g. playbooks/backup.yml).');
        }
        $repoId = (int) ($input['repository_id'] ?? 0);
        $invId = (int) ($input['inventory_id'] ?? 0);
        if ($repoId <= 0 || $invId <= 0) {
            throw new InvalidArgumentException('Repository and Inventory are required for a Task Template.');
        }
        $type = strtolower(trim((string) ($input['type'] ?? '')));
        if (! in_array($type, ['', 'build', 'deploy'], true)) {
            throw new InvalidArgumentException('Template type must be task (empty), build, or deploy.');
        }
        $desc = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) ($input['description'] ?? '')));
        if (strlen($desc) > 500) {
            $desc = substr($desc, 0, 500);
        }

        $surveyVars = [];
        if (is_array($input['survey_vars'] ?? null)) {
            foreach (array_slice($input['survey_vars'], 0, 20) as $sv) {
                if (! is_array($sv)) { continue; }
                $svName = trim((string) ($sv['name'] ?? ''));
                if ($svName === '' || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $svName)) {
                    continue;
                }
                $svType = strtolower(trim((string) ($sv['type'] ?? 'string')));
                if (! in_array($svType, ['string', 'int', 'secret'], true)) {
                    $svType = 'string';
                }
                $surveyVars[] = [
                    'name' => $svName,
                    'title' => trim((string) ($sv['title'] ?? '')) ?: $svName,
                    'description' => trim((string) ($sv['description'] ?? '')),
                    'type' => $svType,
                    'required' => ! empty($sv['required']),
                ];
            }
        }

        $payload = [
            'project_id' => $proj,
            'name' => $name,
            'playbook' => $playbook,
            'description' => $desc,
            'type' => $type,
            'app' => 'ansible',
            'repository_id' => $repoId,
            'inventory_id' => $invId,
            'allow_override_branch_in_task' => ! empty($input['allow_override_branch_in_task']),
            'suppress_success_alerts' => ! empty($input['suppress_success_alerts']),
            'survey_vars' => $surveyVars,
            'task_params' => [
                'allow_override_limit' => array_key_exists('allow_override_limit', $input)
                    ? ! empty($input['allow_override_limit'])
                    : true,
                'allow_override_tags' => ! empty($input['allow_override_tags']),
                'allow_override_skip_tags' => ! empty($input['allow_override_skip_tags']),
            ],
        ];
        $envId = (int) ($input['environment_id'] ?? 0);
        if ($envId > 0) {
            $payload['environment_id'] = $envId;
        }
        $viewId = (int) ($input['view_id'] ?? 0);
        if ($viewId > 0) {
            $payload['view_id'] = $viewId;
        }

        return $payload;
    }

    private function requireName(string $raw, string $label, int $maxLen): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw));
        if ($clean === '' || strlen($clean) > $maxLen) {
            throw new InvalidArgumentException("{$label} must be 1–{$maxLen} characters.");
        }

        return $clean;
    }

    private function bustTemplateCache(int $projectId): void
    {
        try {
            if (class_exists(Cache::class)) {
                Cache::forget("semaphore.templates.p{$projectId}");
            }
        } catch (\Throwable) {
            // Ignore in CLI unit tests without Laravel app container.
        }
    }
}
