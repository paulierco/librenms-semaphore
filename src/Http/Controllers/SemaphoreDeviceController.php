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
        return view('device.tabs.semaphore', [
            'device' => $device,
            'data' => $tab->data($device, $request),
        ]);
    }
}
