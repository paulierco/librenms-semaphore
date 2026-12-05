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
