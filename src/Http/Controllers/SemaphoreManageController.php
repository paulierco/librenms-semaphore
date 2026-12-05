<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
use LibreNMS\Plugins\Semaphore\Services\InventoryBuilder;
use LibreNMS\Plugins\Semaphore\Services\ProjectManagementService;

/**
 * Admin / read-write CRUD endpoints for Semaphore Templates, Views,
 * Repositories, Inventories, Variable Groups, and Key Store entries.
 */
final class SemaphoreManageController
{
    public function storeTemplate(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $username): array {
            $created = $mgmt->createTemplate($request->all(), $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'created', 'template', (int) $created['id'], (string) $created['name']);

            return ['ok' => true, 'template' => $created];
        });
    }

    public function updateTemplate(int $template, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($template, $request, $mgmt, $username): array {
            $updated = $mgmt->updateTemplate($template, $request->all(), $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'updated', 'template', $template, (string) $updated['name']);

            return ['ok' => true, 'template' => $updated];
        });
    }

    public function destroyTemplate(int $template, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($template, $request, $mgmt, $username): array {
            $mgmt->deleteTemplate($template, $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'deleted', 'template', $template);

            return ['ok' => true, 'template_id' => $template];
        });
    }

    public function storeView(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $username): array {
            $created = $mgmt->createView(
                (string) $request->input('title', ''),
                (int) $request->input('position', 0),
                $this->requestedProject($request)
            );
            AuditLogger::recordResourceChange($username, 'created', 'view', (int) $created['id'], (string) $created['title']);

            return ['ok' => true, 'view' => $created];
        });
    }

    public function destroyView(int $view, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($view, $request, $mgmt, $username): array {
            $mgmt->deleteView($view, $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'deleted', 'view', $view);

            return ['ok' => true, 'view_id' => $view];
        });
    }

    public function storeRepository(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $username): array {
            $created = $mgmt->createRepository($request->all(), $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'created', 'repository', (int) $created['id'], (string) $created['name']);

            return ['ok' => true, 'repository' => $created];
        });
    }

    public function destroyRepository(int $repository, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($repository, $request, $mgmt, $username): array {
            $mgmt->deleteRepository($repository, $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'deleted', 'repository', $repository);

            return ['ok' => true, 'repository_id' => $repository];
        });
    }

    public function storeInventory(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $username): array {
            $created = $mgmt->createInventory($request->all(), $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'created', 'inventory', (int) $created['id'], (string) $created['name']);

            return ['ok' => true, 'inventory' => $created];
        });
    }

    public function destroyInventory(int $inventory, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($inventory, $request, $mgmt, $username): array {
            $mgmt->deleteInventory($inventory, $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'deleted', 'inventory', $inventory);

            return ['ok' => true, 'inventory_id' => $inventory];
        });
    }

    public function storeEnvironment(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $username): array {
            $created = $mgmt->createEnvironment($request->all(), $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'created', 'environment', (int) $created['id'], (string) $created['name']);

            return ['ok' => true, 'environment' => $created];
        });
    }

    public function destroyEnvironment(int $environment, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($environment, $request, $mgmt, $username): array {
            $mgmt->deleteEnvironment($environment, $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'deleted', 'environment', $environment);

            return ['ok' => true, 'environment_id' => $environment];
        });
    }

    public function storeKey(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $username): array {
            $created = $mgmt->createKey($request->all(), $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'created', 'key', (int) $created['id'], (string) $created['name']);

            return ['ok' => true, 'key' => $created];
        });
    }

    public function destroyKey(int $key, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($key, $request, $mgmt, $username): array {
            $mgmt->deleteKey($key, $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'deleted', 'key', $key);

            return ['ok' => true, 'key_id' => $key];
        });
    }

    public function updateRepository(int $repository, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($repository, $request, $mgmt, $username): array {
            $updated = $mgmt->updateRepository($repository, $request->all(), $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'updated', 'repository', $repository, (string) $updated['name']);

            return ['ok' => true, 'repository' => $updated];
        });
    }

    public function updateInventory(int $inventory, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($inventory, $request, $mgmt, $username): array {
            $updated = $mgmt->updateInventory($inventory, $request->all(), $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'updated', 'inventory', $inventory, (string) $updated['name']);

            return ['ok' => true, 'inventory' => $updated];
        });
    }

    public function updateEnvironment(int $environment, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($environment, $request, $mgmt, $username): array {
            $updated = $mgmt->updateEnvironment($environment, $request->all(), $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'updated', 'environment', $environment, (string) $updated['name']);

            return ['ok' => true, 'environment' => $updated];
        });
    }

    public function storeIntegration(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $username): array {
            $created = $mgmt->createIntegration($request->all(), $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'created', 'integration', (int) $created['id'], (string) $created['name']);

            return ['ok' => true, 'integration' => $created];
        });
    }

    public function destroyIntegration(int $integration, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($integration, $request, $mgmt, $username): array {
            $mgmt->deleteIntegration($integration, $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'deleted', 'integration', $integration);

            return ['ok' => true, 'integration_id' => $integration];
        });
    }

    public function updateProject(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $username): array {
            $updated = $mgmt->updateProject($request->all(), $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'updated', 'project', (int) $updated['id'], (string) $updated['name']);

            return ['ok' => true, 'project' => $updated];
        });
    }

    public function storeProject(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $username): array {
            $created = $mgmt->createProject($request->all());
            AuditLogger::recordResourceChange($username, 'created', 'project', (int) $created['id'], (string) $created['name']);

            return ['ok' => true, 'project' => $created];
        });
    }

    public function restoreProject(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $username): array {
            $restored = $mgmt->restoreProject((string) $request->input('backup_json', ''));
            AuditLogger::recordResourceChange($username, 'restored', 'project', (int) $restored['id'], (string) $restored['name']);

            return ['ok' => true, 'project' => $restored];
        });
    }

    public function storeProjectUser(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $username): array {
            $uid = (int) $request->input('user_id', 0);
            $role = (string) $request->input('role', 'task_runner');
            $mgmt->addProjectUser($uid, $role, $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, "added (role={$role})", 'project_user', $uid);

            return ['ok' => true, 'user_id' => $uid, 'role' => $role];
        });
    }

    public function updateProjectUser(int $user, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($user, $request, $mgmt, $username): array {
            $role = (string) $request->input('role', 'task_runner');
            $mgmt->updateProjectUserRole($user, $role, $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, "updated role to {$role}", 'project_user', $user);

            return ['ok' => true, 'user_id' => $user, 'role' => $role];
        });
    }

    public function destroyProjectUser(int $user, Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $username = (string) ($request->user()?->username ?: 'user');

        return $this->handle(function () use ($user, $request, $mgmt, $username): array {
            $mgmt->removeProjectUser($user, $this->requestedProject($request));
            AuditLogger::recordResourceChange($username, 'removed', 'project_user', $user);

            return ['ok' => true, 'user_id' => $user];
        });
    }

    /**
     * Push a LibreNMS Device Group (or all authorized devices) into a Semaphore static inventory.
     */
    public function syncGroupInventory(Request $request, ProjectManagementService $mgmt): JsonResponse
    {
        $this->authorizeManage();
        $user = $request->user();
        $username = (string) ($user?->username ?: 'user');

        return $this->handle(function () use ($request, $mgmt, $user, $username): array {
            $groupId = (int) $request->input('group_id', 0);
            $groupName = null;
            if ($groupId > 0) {
                $group = DeviceGroup::query()->hasAccess($user)->where('id', $groupId)->first();
                if ($group === null) {
                    throw new \InvalidArgumentException('Selected LibreNMS Device Group is not accessible.');
                }
                $groupName = (string) $group->name;
                $candidates = $group->devices()->get(['devices.device_id', 'hostname', 'display', 'sysName', 'os', 'ip']);
            } else {
                $candidates = Device::query()->hasAccess($user)->orderBy('hostname')->limit(1000)
                    ->get(['device_id', 'hostname', 'display', 'sysName', 'os', 'ip']);
            }

            $devices = [];
            foreach ($candidates as $dev) {
                if (Gate::forUser($user)->allows('view', $dev)) {
                    $devices[] = $dev;
                }
            }
            $built = InventoryBuilder::buildIni($devices, $groupName);

            $name = trim((string) $request->input('name', ''));
            if ($name === '') {
                $name = 'LibreNMS - '.($groupName ?? 'All devices');
            }

            $result = $mgmt->syncStaticInventory(
                $name,
                $built['ini'],
                $built['hostCount'],
                (int) $request->input('ssh_key_id', 0),
                (int) $request->input('inventory_id', 0),
                $this->requestedProject($request)
            );
            AuditLogger::recordResourceChange(
                $username,
                "{$result['action']} from LibreNMS sync ({$result['hostCount']} hosts)",
                'inventory',
                (int) $result['id'],
                (string) $result['name']
            );

            return ['ok' => true, 'inventory' => $result];
        });
    }

    private function authorizeManage(): void
    {
        abort_unless(
            SemaphoreServiceProvider::isEnabled()
                && SemaphoreServiceProvider::isConfigured()
                && (bool) config('semaphore.manage_project', true),
            404
        );
        Gate::authorize('update', Device::class);
    }

    private function requestedProject(Request $request): ?int
    {
        $raw = $request->input('project_id', $request->query('project'));
        if (is_scalar($raw) && ctype_digit((string) $raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return null;
    }

    /** @param callable():array<string,mixed> $fn */
    private function handle(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }
}
