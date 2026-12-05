<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\InventoryBuilder;

/**
 * Opt-in Sanctum-authenticated Ansible dynamic inventory endpoint.
 * Emits only devices and groups the authenticated API user is authorized to view.
 */
final class SemaphoreInventoryController
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(
            SemaphoreServiceProvider::isEnabled() && config('semaphore.inventory_enabled', false),
            404
        );
        $user = $request->user();
        abort_unless($user !== null, 401);

        $authorizedDevices = [];
        $devices = Device::query()
            ->hasAccess($user)
            ->orderBy('hostname')
            ->get(['device_id', 'hostname', 'display', 'sysName', 'os', 'ip']);

        foreach ($devices as $device) {
            if (! Gate::forUser($user)->allows('view', $device)) {
                continue;
            }
            $authorizedDevices[] = $device;
        }

        $groupDeviceIds = [];
        $groups = DeviceGroup::query()
            ->hasAccess($user)
            ->orderBy('name')
            ->with(['devices' => static fn ($q) => $q->select(['devices.device_id'])])
            ->get(['id', 'name']);

        foreach ($groups as $group) {
            $ids = [];
            foreach ($group->devices as $dev) {
                $ids[] = (int) $dev->device_id;
            }
            $groupDeviceIds[(string) $group->name] = $ids;
        }

        return response()->json(InventoryBuilder::build($authorizedDevices, $groupDeviceIds));
    }
}
