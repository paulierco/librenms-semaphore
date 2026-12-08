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
use LibreNMS\Plugins\Semaphore\Services\FirmwareComplianceService;
use LibreNMS\Plugins\Semaphore\Services\FirmwarePolicyStore;
use LibreNMS\Plugins\Semaphore\Services\SiteCalendarService;

final class SemaphoreCalendarController
{
    public function index(SiteCalendarService $calendars): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        return response()->json(['ok' => true, 'calendars' => $calendars->all()]);
    }

    public function store(Request $request, SiteCalendarService $calendars): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('plugin.admin');

        try {
            $saved = $calendars->upsert($request->all());
            $username = (string) ($request->user()?->username ?: 'admin');
            AuditLogger::recordResourceChange($username, 'updated site change calendar', 'site_calendar', (int) ($saved['id'] ?? 0));

            return response()->json(['ok' => true, 'calendar' => $saved]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to save site change calendar.', 500, ['action' => 'calendar.store']);
        }
    }

    public function destroy(int $calendar, Request $request, SiteCalendarService $calendars): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('plugin.admin');

        $deleted = $calendars->delete($calendar);
        if ($deleted) {
            $username = (string) ($request->user()?->username ?: 'admin');
            AuditLogger::recordResourceChange($username, 'deleted site change calendar', 'site_calendar', $calendar);
        }

        return response()->json(['ok' => $deleted], $deleted ? 200 : 404);
    }

    /** 4.8 Multi-stage firmware upgrade plan for a specific LibreNMS device. */
    public function upgradePlan(Device $device, FirmwarePolicyStore $policyStore): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('view', $device);

        $os = strtolower(trim((string) ($device->os ?? '')));
        $hw = trim((string) ($device->hardware ?? ''));
        $policy = FirmwareComplianceService::matchPolicy($os, $hw, $policyStore->all());

        $plan = FirmwareComplianceService::buildMultiStagePlan([
            'device_id' => (int) $device->device_id,
            'hostname' => (string) $device->hostname,
            'os' => $os,
            'hardware' => $hw,
            'version' => (string) ($device->version ?? ''),
        ], $policy);

        return response()->json(['ok' => true, 'plan' => $plan]);
    }
}
