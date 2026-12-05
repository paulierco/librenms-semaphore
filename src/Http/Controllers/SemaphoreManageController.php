<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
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
