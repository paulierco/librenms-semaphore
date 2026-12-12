<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

/**
 * NAC Rollout Campaign Service (Section 2.2 #8):
 * Classifies access ports for 802.1X & MAC authentication rollouts while integrating
 * existing infrastructure protection rules (PortAutomationService), excluded VLANs,
 * and special-purpose interfaces, plus post-deployment NAC health monitoring.
 */
final class NacCampaignService
{
    /**
     * Classify a fleet's ports into NAC campaign eligibility buckets.
     *
     * @param list<array{
     *   port_id?:int,
     *   device_id?:int,
     *   ifName?:string,
     *   ifDescr?:string,
     *   ifAlias?:string,
     *   ifType?:string,
     *   vlan_id?:int,
     *   is_trunk?:bool,
     *   is_lacp_member?:bool,
     *   has_lldp_neighbor?:bool,
     *   dot1x_enabled?:bool,
     *   mab_enabled?:bool
     * }> $ports
     * @param array{excluded_vlans?:list<int>,manual_review_keywords?:list<string>} $rules
     * @return array{
     *   total_ports:int,
     *   eligible_access_ports:int,
     *   already_compliant:int,
     *   pending_configuration:int,
     *   excluded_vlans:int,
     *   lag_members:int,
     *   infrastructure_links:int,
     *   manual_review:int,
     *   pending_ports:list<array<string,mixed>>
     * }
     */
    public static function classifyPorts(array $ports, array $rules = []): array
    {
        $excludedVlanMap = array_fill_keys(array_map('intval', $rules['excluded_vlans'] ?? []), true);
        $reviewKeywords = $rules['manual_review_keywords'] ?? ['plc', 'scada', 'alarm', 'badge', 'camera', 'cctv', 'medical', 'bms', 'hvac'];

        $counts = [
            'total_ports' => count($ports),
            'eligible_access_ports' => 0,
            'already_compliant' => 0,
            'pending_configuration' => 0,
            'excluded_vlans' => 0,
            'lag_members' => 0,
            'infrastructure_links' => 0,
            'manual_review' => 0,
        ];
        $pendingPorts = [];

        foreach ($ports as $p) {
            $name = strtolower(trim((string) ($p['ifName'] ?? $p['ifDescr'] ?? '')));
            $alias = strtolower(trim((string) ($p['ifAlias'] ?? '')));
            $type = strtolower(trim((string) ($p['ifType'] ?? '')));
            $vlan = (int) ($p['vlan_id'] ?? 0);

            // 1. LAG / LACP members
            if (! empty($p['is_lacp_member']) || $type === 'ieee8023adlag' || str_contains($name, 'port-channel') || str_starts_with($name, 'po')) {
                $counts['lag_members']++;
                continue;
            }

            // 2. Infrastructure / uplink / trunk / management ports (reuses PortAutomationService guardrails)
            $prot = PortAutomationService::evaluatePortProtection($p);
            if ($prot['protected']) {
                $counts['infrastructure_links']++;
                continue;
            }

            // 3. Excluded non-data VLANs
            if ($vlan > 0 && isset($excludedVlanMap[$vlan])) {
                $counts['excluded_vlans']++;
                continue;
            }

            // 4. Special-purpose interfaces requiring manual review
            $needsReview = false;
            foreach ($reviewKeywords as $kw) {
                $k = strtolower(trim((string) $kw));
                if ($k !== '' && str_contains($alias, $k)) {
                    $needsReview = true;
                    break;
                }
            }
            if ($needsReview) {
                $counts['manual_review']++;
                continue;
            }

            // 5. Eligible access port
            $counts['eligible_access_ports']++;
            if (! empty($p['dot1x_enabled']) || ! empty($p['mab_enabled'])) {
                $counts['already_compliant']++;
            } else {
                $counts['pending_configuration']++;
                $pendingPorts[] = [
                    'port_id' => (int) ($p['port_id'] ?? 0),
                    'device_id' => (int) ($p['device_id'] ?? 0),
                    'ifName' => (string) ($p['ifName'] ?? $p['ifDescr'] ?? ''),
                    'ifAlias' => (string) ($p['ifAlias'] ?? ''),
                    'vlan_id' => $vlan,
                ];
            }
        }

        return $counts + ['pending_ports' => $pendingPorts];
    }

    /**
     * Evaluate post-deployment NAC health metrics against baseline & thresholds.
     *
     * @param array{
     *   authenticated_endpoints?:int,
     *   mab_fallback_count?:int,
     *   radius_failures?:int,
     *   connected_endpoints?:int
     * } $before
     * @param array{
     *   auth_success_rate?:float,
     *   authenticated_endpoints?:int,
     *   mab_fallback_count?:int,
     *   radius_failures?:int,
     *   unexpected_vlan_assignments?:int,
     *   connected_endpoints?:int
     * } $after
     * @param array{
     *   min_auth_success_rate?:float,
     *   max_radius_failure_delta?:int,
     *   max_mab_fallback_delta?:int,
     *   max_endpoint_drop_pct?:float
     * } $thresholds
     * @return array{passed:bool,issues:list<string>,metrics:array<string,mixed>}
     */
    public static function evaluatePostNacHealth(array $before, array $after, array $thresholds = []): array
    {
        $minSuccess = (float) ($thresholds['min_auth_success_rate'] ?? 95.0);
        $maxRadiusDelta = (int) ($thresholds['max_radius_failure_delta'] ?? 10);
        $maxMabDelta = (int) ($thresholds['max_mab_fallback_delta'] ?? 25);
        $maxDropPct = (float) ($thresholds['max_endpoint_drop_pct'] ?? 10.0);

        $issues = [];
        $authRate = isset($after['auth_success_rate']) ? (float) $after['auth_success_rate'] : 100.0;
        if ($authRate < $minSuccess) {
            $issues[] = "Authentication success rate dropped to {$authRate}% (min {$minSuccess}%).";
        }

        $mabDelta = max(0, (int) ($after['mab_fallback_count'] ?? 0) - (int) ($before['mab_fallback_count'] ?? 0));
        if ($mabDelta > $maxMabDelta) {
            $issues[] = "MAC authentication fallback increased by +{$mabDelta} (max +{$maxMabDelta}).";
        }

        $radDelta = max(0, (int) ($after['radius_failures'] ?? 0) - (int) ($before['radius_failures'] ?? 0));
        if ($radDelta > $maxRadiusDelta) {
            $issues[] = "RADIUS failures increased by +{$radDelta} (max +{$maxRadiusDelta}).";
        }

        $unexpVlan = (int) ($after['unexpected_vlan_assignments'] ?? 0);
        if ($unexpVlan > 0) {
            $issues[] = "{$unexpVlan} unexpected VLAN assignment(s) detected.";
        }

        $bConn = (int) ($before['connected_endpoints'] ?? 0);
        $aConn = (int) ($after['connected_endpoints'] ?? $bConn);
        $dropPct = $bConn > 0 ? round((max(0, $bConn - $aConn) / $bConn) * 100, 1) : 0.0;
        if ($bConn > 0 && $dropPct > $maxDropPct) {
            $issues[] = "Previously connected endpoints dropped by {$dropPct}% ({$bConn} -> {$aConn}, max {$maxDropPct}%).";
        }

        $authEpDelta = (int) ($after['authenticated_endpoints'] ?? 0) - (int) ($before['authenticated_endpoints'] ?? 0);

        return [
            'passed' => $issues === [],
            'issues' => $issues,
            'metrics' => [
                'auth_success_rate' => $authRate,
                'mab_fallback_delta' => $mabDelta,
                'radius_failure_delta' => $radDelta,
                'unexpected_vlan_assignments' => $unexpVlan,
                'endpoint_drop_pct' => $dropPct,
                'authenticated_endpoints_delta' => $authEpDelta,
            ],
        ];
    }
}
