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
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\FirmwareCampaignService;
use LibreNMS\Plugins\Semaphore\Services\FirmwarePolicyStore;
use LibreNMS\Plugins\Semaphore\Services\ImmutablePlanService;
use LibreNMS\Plugins\Semaphore\Services\RolloutStore;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

/**
 * Handles:
 *   - 2.2 #6 Immutable Execution Plans (freeze, list, verify drift before execution)
 *   - 2.2 #7 Firmware Campaign Management Dashboard (per-platform fleet progress)
 */
final class SemaphorePlanController
{
    public function index(Request $request, ImmutablePlanService $plans): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $rawProj = $request->query('project');
        $proj = is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null;

        return response()->json(['ok' => true, 'plans' => $plans->recent($proj, 25)]);
    }

    public function store(Request $request, TaskService $tasks, ImmutablePlanService $plans): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $rawProj = $request->input('project_id', $request->query('project'));
            $proj = $tasks->resolveProjectId(is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null);
            $templateId = (int) $request->input('template_id', 0);
            if ($templateId <= 0) {
                throw new InvalidArgumentException('template_id is required.');
            }
            $username = (string) ($request->user()?->username ?: 'user');
            $frozen = $plans->freeze($proj, $templateId, $username, $request->all());
            AuditLogger::recordResourceChange($username, 'froze immutable execution plan', 'execution_plan', (int) ($frozen['id'] ?? 0));

            return response()->json(['ok' => true, 'plan' => $frozen], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to freeze execution plan.', 500, ['action' => 'plan.store']);
        }
    }

    public function verify(int $plan, Request $request, ImmutablePlanService $plans): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        $frozen = $plans->find($plan);
        if ($frozen === null) {
            return response()->json(['ok' => false, 'error' => "Immutable execution plan #{$plan} not found."], 404);
        }

        try {
            $check = ImmutablePlanService::verifyIntegrity($frozen, $request->all());

            return response()->json(['ok' => $check['valid'], 'plan_uuid' => $frozen['plan_uuid'], 'version' => $frozen['version']] + $check, $check['valid'] ? 200 : 409);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function campaigns(Request $request, FirmwarePolicyStore $policyStore, RolloutStore $rolloutStore): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $user = $request->user();
        $devices = [];
        foreach (Device::query()
            ->hasAccess($user)
            ->with(['location' => static fn ($q) => $q->select(['id', 'location'])])
            ->get(['device_id', 'hostname', 'os', 'hardware', 'version', 'location_id']) as $d) {
            $devices[] = [
                'device_id' => (int) $d->device_id,
                'hostname' => (string) $d->hostname,
                'os' => (string) ($d->os ?? ''),
                'hardware' => (string) ($d->hardware ?? ''),
                'version' => (string) ($d->version ?? ''),
                'location' => trim((string) ($d->location->location ?? '')),
            ];
        }

        $campaigns = FirmwareCampaignService::buildCampaigns(
            $devices,
            $policyStore->all(),
            $rolloutStore->recentForProject(null, 50)
        );

        return response()->json(['ok' => true, 'campaigns' => $campaigns]);
    }
}
