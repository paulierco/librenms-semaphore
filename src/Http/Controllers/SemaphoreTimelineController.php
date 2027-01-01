<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\DeviceTimelineService;

/**
 * Read-only vertical automation timeline endpoint for a single device (Finding B4).
 */
final class SemaphoreTimelineController
{
    public function show(Device $device, Request $request, DeviceTimelineService $timeline): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);

        $rawType = $request->query('type');
        $type = is_string($rawType) ? $rawType : null;
        $rawLimit = $request->query('limit');
        $limit = is_scalar($rawLimit) && ctype_digit((string) $rawLimit) ? (int) $rawLimit : 60;

        $events = $timeline->forDevice((int) $device->device_id, $type, $limit);

        return response()->json([
            'ok' => true,
            'device_id' => (int) $device->device_id,
            'hostname' => (string) $device->hostname,
            'events' => $events,
        ]);
    }
}
