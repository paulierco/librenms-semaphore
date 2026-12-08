<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use InvalidArgumentException;

/**
 * Per-Port Automation Service with Infrastructure Protection Guardrails (Section 4.2):
 * Supports port-aware Semaphore templates (diagnostics, enable/disable, access VLAN,
 * 802.1X, clear auth session, reset PoE, transceiver/cable diagnostics) while strictly
 * protecting uplinks, trunks, LACP/LAG members, management ports, and infrastructure links.
 */
final class PortAutomationService
{
    public const ACTIONS = [
        'diagnostics' => ['label' => 'Show interface diagnostics', 'mutating' => false],
        'transceiver_diag' => ['label' => 'Collect transceiver diagnostics', 'mutating' => false],
        'cable_diag' => ['label' => 'Run cable diagnostics', 'mutating' => false],
        'check_dot1x' => ['label' => 'Check 802.1X status', 'mutating' => false],
        'mac_table' => ['label' => 'Retrieve MAC addresses', 'mutating' => false],
        'clear_auth' => ['label' => 'Clear authentication session', 'mutating' => true],
        'reset_poe' => ['label' => 'Reset PoE', 'mutating' => true],
        'change_vlan' => ['label' => 'Change access VLAN', 'mutating' => true],
        'enable_dot1x' => ['label' => 'Enable 802.1X', 'mutating' => true],
        'disable_port' => ['label' => 'Disable interface', 'mutating' => true],
        'enable_port' => ['label' => 'Enable interface', 'mutating' => true],
    ];

    /**
     * Evaluate whether a LibreNMS port is an infrastructure/protected port that MUST NOT
     * be modified by standard port automation actions.
     *
     * @param array{
     *   ifName?:string,
     *   ifDescr?:string,
     *   ifAlias?:string,
     *   ifType?:string,
     *   is_trunk?:bool,
     *   is_lacp_member?:bool,
     *   has_lldp_neighbor?:bool
     * } $port
     * @return array{protected:bool,reasons:list<string>}
     */
    public static function evaluatePortProtection(array $port): array
    {
        $reasons = [];
        $name = strtolower(trim((string) ($port['ifName'] ?? $port['ifDescr'] ?? '')));
        $alias = strtolower(trim((string) ($port['ifAlias'] ?? '')));
        $type = strtolower(trim((string) ($port['ifType'] ?? '')));
        $combined = $name.' '.$alias;

        if (! empty($port['has_lldp_neighbor'])) {
            $reasons[] = 'Active LLDP/CDP infrastructure neighbor detected on port';
        }
        if (! empty($port['is_lacp_member']) || $type === 'ieee8023adlag' || str_contains($name, 'port-channel') || str_contains($name, 'lag') || str_starts_with($name, 'po')) {
            $reasons[] = 'LACP / Port-Channel aggregation port or member';
        }
        if (! empty($port['is_trunk']) || str_contains($alias, 'trunk') || str_contains($alias, 'uplink') || str_contains($alias, 'backbone') || str_contains($alias, 'core') || str_contains($alias, 'dist')) {
            $reasons[] = 'Uplink / trunk / infrastructure description detected';
        }
        if (preg_match('/\b(mgmt|management|oob|loopback|vlan\d+|vrf|stack|vc)\b/', $combined) || in_array($type, ['softwareloopback', 'l3ipvlan', 'propvirtual'], true)) {
            $reasons[] = 'Management / virtual / stack interface';
        }

        return [
            'protected' => $reasons !== [],
            'reasons' => $reasons,
        ];
    }

    /**
     * Validate a port action request and build sanitized Semaphore survey variables.
     *
     * @param array<string,mixed> $port
     * @param array<string,mixed> $params
     * @return array{action:string,mutating:bool,survey:array<string,string>}
     */
    public static function validatePortAction(
        string $action,
        array $port,
        array $params = [],
        bool $allowProtectedOverride = false,
        string $overrideReason = '',
    ): array {
        $act = strtolower(trim($action));
        if (! isset(self::ACTIONS[$act])) {
            throw new InvalidArgumentException("Unsupported port action '{$action}'.");
        }
        $ifName = trim((string) ($port['ifName'] ?? $port['ifDescr'] ?? ''));
        if ($ifName === '' || ! preg_match('/\A[A-Za-z0-9_.\/:-]{1,64}\z/', $ifName)) {
            throw new InvalidArgumentException('Port does not have a valid safe interface name.');
        }

        $mutating = (bool) self::ACTIONS[$act]['mutating'];
        if ($mutating) {
            $prot = self::evaluatePortProtection($port);
            if ($prot['protected'] && ! ($allowProtectedOverride && trim($overrideReason) !== '')) {
                throw new InvalidArgumentException(
                    "Port '{$ifName}' is protected from '{$act}': ".implode('; ', $prot['reasons']).'.'
                );
            }
        }

        $survey = [
            'interface_name' => $ifName,
            'port_action' => $act,
        ];

        if ($act === 'change_vlan') {
            $vlan = (int) ($params['vlan_id'] ?? 0);
            if ($vlan < 1 || $vlan > 4094) {
                throw new InvalidArgumentException('Access VLAN ID must be between 1 and 4094.');
            }
            $survey['vlan_id'] = (string) $vlan;
        }

        return [
            'action' => $act,
            'mutating' => $mutating,
            'survey' => $survey,
        ];
    }
}
