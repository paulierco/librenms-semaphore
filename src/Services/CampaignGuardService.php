<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

/**
 * Automatic Campaign Pause Conditions (Section 2.2 #9):
 * Evaluates fleet-wide deployment health thresholds across an entire rollout campaign
 * and triggers an automatic safety stop when any configured threshold is breached:
 *   - Failure rate exceeds max_failure_pct (default 5%)
 *   - Multiple failures occur at the same location (default >= 2)
 *   - Authentication failures increase significantly
 *   - Unexpected redundant link disappears
 *   - New critical site alert appears
 *   - Monitoring data becomes unavailable
 */
final class CampaignGuardService
{
    public const DEFAULTS = [
        'max_failure_pct' => 5.0,
        'max_failures_per_site' => 2,
        'max_auth_failure_delta' => 10,
        'pause_on_redundant_link_loss' => true,
        'pause_on_critical_site_alert' => true,
        'pause_on_monitoring_unavailable' => true,
    ];

    /**
     * Evaluate campaign-level pause conditions.
     *
     * @param array{
     *   total_devices?:int,
     *   failed_devices?:int,
     *   failed_by_site?:array<string,int>,
     *   auth_failure_delta?:int,
     *   redundant_link_lost?:bool,
     *   new_critical_site_alerts?:int,
     *   monitoring_unavailable?:bool
     * } $signals
     * @param array<string,mixed> $thresholds
     * @return array{should_pause:bool,triggered_rules:list<string>,reason:string}
     */
    public static function evaluate(array $signals, array $thresholds = []): array
    {
        $cfg = array_merge(self::DEFAULTS, $thresholds);
        $triggered = [];

        $total = max(0, (int) ($signals['total_devices'] ?? 0));
        $failed = max(0, (int) ($signals['failed_devices'] ?? 0));
        $maxPct = (float) $cfg['max_failure_pct'];
        if ($total > 0 && $maxPct > 0.0) {
            $pct = round(($failed / $total) * 100, 1);
            if ($pct > $maxPct) {
                $triggered[] = "Failure rate {$pct}% ({$failed}/{$total}) exceeded threshold {$maxPct}%";
            }
        }

        $maxPerSite = max(1, (int) $cfg['max_failures_per_site']);
        $bySite = is_array($signals['failed_by_site'] ?? null) ? $signals['failed_by_site'] : [];
        foreach ($bySite as $site => $cnt) {
            if ((int) $cnt >= $maxPerSite) {
                $triggered[] = "Multiple failures at site '{$site}' ({$cnt} >= {$maxPerSite})";
            }
        }

        $authDelta = (int) ($signals['auth_failure_delta'] ?? 0);
        if ($authDelta > (int) $cfg['max_auth_failure_delta']) {
            $triggered[] = "Authentication failures spiked by +{$authDelta} (threshold {$cfg['max_auth_failure_delta']})";
        }

        if (! empty($cfg['pause_on_redundant_link_loss']) && ! empty($signals['redundant_link_lost'])) {
            $triggered[] = 'Unexpected redundant infrastructure link disappeared';
        }

        if (! empty($cfg['pause_on_critical_site_alert']) && (int) ($signals['new_critical_site_alerts'] ?? 0) > 0) {
            $triggered[] = (int) $signals['new_critical_site_alerts'].' new critical site alert(s) appeared';
        }

        if (! empty($cfg['pause_on_monitoring_unavailable']) && ! empty($signals['monitoring_unavailable'])) {
            $triggered[] = 'LibreNMS monitoring data became unavailable';
        }

        return [
            'should_pause' => $triggered !== [],
            'triggered_rules' => $triggered,
            'reason' => $triggered !== []
                ? 'Automatic campaign pause: '.implode('; ', $triggered).'.'
                : 'All campaign health thresholds within limits.',
        ];
    }
}
