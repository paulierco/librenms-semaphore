<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/InventoryBuilder.php';

use LibreNMS\Plugins\Semaphore\Services\InventoryBuilder;

function config(string $key, mixed $default = null): mixed
{
    return match ($key) {
        'semaphore.target_field' => 'hostname',
        default => $default,
    };
}

function expectTrue(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

$devices = [
    (object) ['device_id' => 1, 'hostname' => 'core-rtr1.lan', 'display' => 'Core Router', 'sysName' => 'core-rtr1', 'os' => 'routeros', 'ip' => inet_pton('192.0.2.1')],
    (object) ['device_id' => 2, 'hostname' => 'sw-access1.lan', 'display' => '', 'sysName' => 'sw-access1', 'os' => 'aos', 'ip' => '192.0.2.2'],
    (object) ['device_id' => 3, 'hostname' => 'bad host!', 'display' => '', 'sysName' => '', 'os' => 'ios', 'ip' => '192.0.2.3'],
];

$inv = InventoryBuilder::build($devices, [
    'Bocsig Switches' => [2, 999],
    'Core Routers' => [1],
]);

expectTrue($inv['all']['hosts'] === ['core-rtr1.lan', 'sw-access1.lan'], 'all group contains only valid hostnames');
expectTrue($inv['_meta']['hostvars']['core-rtr1.lan']['ansible_host'] === '192.0.2.1'
    && $inv['_meta']['hostvars']['core-rtr1.lan']['ansible_network_os'] === 'community.routeros.routeros',
    'RouterOS hostvars include decoded ansible_host and ansible_network_os');
expectTrue($inv['_meta']['hostvars']['sw-access1.lan']['ansible_network_os'] === 'alcatel_aos',
    'Alcatel AOS maps ansible_network_os');
expectTrue($inv['os_routeros']['hosts'] === ['core-rtr1.lan'] && $inv['os_aos']['hosts'] === ['sw-access1.lan'],
    'OS groups generated cleanly');
expectTrue($inv['group_bocsig_switches']['hosts'] === ['sw-access1.lan'] && $inv['group_core_routers']['hosts'] === ['core-rtr1.lan'],
    'LibreNMS Device Groups mapped to group_<slug> and omit unauthorized/missing device IDs');

// Structural security & RBAC checks.
$routes = (string) file_get_contents(__DIR__.'/../routes/web.php');
$taskCtrl = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreTaskController.php');
$invCtrl = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreInventoryController.php');

expectTrue(str_contains($routes, "Route::middleware(['api'])") && str_contains($routes, '/plugin/semaphore/inventory'),
    'inventory endpoint uses api middleware (auth:sanctum)');
expectTrue(str_contains($taskCtrl, "Gate::authorize('update', \$device)")
    && str_contains($taskCtrl, "Gate::authorize('update', Device::class)")
    && str_contains($taskCtrl, "Gate::authorize('viewAny', Device::class)"),
    'SemaphoreTaskController enforces update RBAC for run/stop and viewAny for logs');
expectTrue(str_contains($invCtrl, 'hasAccess($user)') && str_contains($invCtrl, "allows('view', \$device)")
    && str_contains($invCtrl, "config('semaphore.inventory_enabled', false)"),
    'SemaphoreInventoryController is opt-in and enforces per-device view authorization');

$mgmtCtrlSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreManageController.php');
expectTrue(str_contains($mgmtCtrlSrc, "Gate::authorize('plugin.admin')")
    && ! str_contains($mgmtCtrlSrc, "Gate::authorize('update', Device::class)")
    && str_contains($mgmtCtrlSrc, "config('semaphore.manage_project', false)")
    && str_contains($mgmtCtrlSrc, "config('semaphore.manage_users', false)")
    && str_contains($mgmtCtrlSrc, "'Cache-Control', 'no-store, private'"),
    'SemaphoreManageController enforces plugin.admin RBAC, default-false manage_project/manage_users guards, and no-store on tokens');

$settingsCtrlSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/SemaphoreSettingsController.php');
expectTrue(str_contains($settingsCtrlSrc, "Gate::authorize('plugin.admin')")
    && str_contains($settingsCtrlSrc, "except('token')"),
    'SemaphoreSettingsController enforces plugin.admin RBAC and never flashes token back');

$iniBuilt = InventoryBuilder::buildIni($devices, 'Core Switches');
expectTrue($iniBuilt['hostCount'] === 2
    && str_contains($iniBuilt['ini'], 'core-rtr1.lan ansible_host=192.0.2.1 ansible_network_os=community.routeros.routeros')
    && str_contains($iniBuilt['ini'], '[group_core_switches]')
    && str_contains($iniBuilt['ini'], '[os_routeros]'),
    'InventoryBuilder::buildIni() renders Semaphore-ready static INI with hostvars and groups');

echo "All InventoryBuilder and RBAC structural tests passed.\n";
