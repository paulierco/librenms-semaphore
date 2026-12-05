<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

/**
 * Builds standard Ansible dynamic inventory JSON from authorized LibreNMS devices
 * and LibreNMS Device Groups.
 */
final class InventoryBuilder
{
    private const NETWORK_OS_MAP = [
        'routeros' => 'community.routeros.routeros',
        'ios' => 'cisco.ios.ios',
        'iosxe' => 'cisco.ios.ios',
        'iosxr' => 'cisco.iosxr.iosxr',
        'nxos' => 'cisco.nxos.nxos',
        'eos' => 'arista.eos.eos',
        'junos' => 'junipernetworks.junos.junos',
        'vyos' => 'vyos.vyos.vyos',
        'fortigate' => 'fortinet.fortios.fortios',
        'aos' => 'alcatel_aos',
        'aos7' => 'alcatel_aos',
        'aos8' => 'alcatel_aos',
        'arubaos-cx' => 'arubanetworks.aoscx.aoscx',
        'procurve' => 'arubanetworks.aos_switch.aos_switch',
    ];

    /**
     * Build standard Ansible dynamic inventory JSON.
     *
     * @param iterable<object> $devices
     * @param array<string,list<int>> $groupDeviceIds Map of LibreNMS group name -> list of device_ids
     * @return array<string,mixed>
     */
    public static function build(iterable $devices, array $groupDeviceIds = [], ?string $targetField = null): array
    {
        $hostvars = [];
        $allHosts = [];
        $osGroups = [];
        $deviceIdToHost = [];

        foreach ($devices as $device) {
            $host = SemaphorePolicy::deviceTarget($device, $targetField);
            if ($host === null) {
                continue;
            }
            $deviceId = (int) ($device->device_id ?? 0);
            $ip = SemaphorePolicy::deviceIp($device);
            $os = strtolower(trim((string) ($device->os ?? '')));
            $vars = [
                'ansible_host' => $ip ?? $host,
                'librenms_device_id' => $deviceId,
                'librenms_hostname' => trim((string) ($device->hostname ?? $host)),
                'librenms_os' => $os !== '' ? $os : 'unknown',
                'librenms_display' => trim((string) ($device->display ?? '')),
                'librenms_sysname' => trim((string) ($device->sysName ?? '')),
            ];
            if ($os !== '' && isset(self::NETWORK_OS_MAP[$os])) {
                $vars['ansible_network_os'] = self::NETWORK_OS_MAP[$os];
            }

            $hostvars[$host] = $vars;
            $allHosts[$host] = true;
            if ($deviceId > 0) {
                $deviceIdToHost[$deviceId] = $host;
            }
            if ($os !== '') {
                $osKey = 'os_'.SemaphorePolicy::ansibleGroupSlug($os);
                $osGroups[$osKey][$host] = true;
            }
        }

        $inventory = [
            '_meta' => ['hostvars' => $hostvars],
            'all' => ['hosts' => array_values(array_keys($allHosts))],
        ];

        ksort($osGroups);
        foreach ($osGroups as $osKey => $hosts) {
            $inventory[$osKey] = ['hosts' => array_values(array_keys($hosts))];
        }

        ksort($groupDeviceIds);
        foreach ($groupDeviceIds as $groupName => $ids) {
            $members = [];
            foreach ($ids as $id) {
                if (isset($deviceIdToHost[(int) $id])) {
                    $members[$deviceIdToHost[(int) $id]] = true;
                }
            }
            if ($members !== []) {
                $groupKey = 'group_'.SemaphorePolicy::ansibleGroupSlug((string) $groupName);
                $inventory[$groupKey] = ['hosts' => array_values(array_keys($members))];
            }
        }

        return $inventory;
    }
}
