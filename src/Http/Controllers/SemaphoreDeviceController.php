<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\Request;
use LibreNMS\Plugins\Semaphore\Tabs\SemaphoreTab;

final class SemaphoreDeviceController
{
    public function __invoke(Device $device, Request $request, SemaphoreTab $tab): mixed
    {
        return response()->view('device.tabs.semaphore', [
            'device' => $device,
            'data' => $tab->data($device, $request),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }
}
