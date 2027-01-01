<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use LibreNMS\Plugins\Semaphore\DTO\PolicyContext;
use LibreNMS\Plugins\Semaphore\DTO\PolicyDecision;

/**
 * Single authoritative gate for template policy checks across every execution path
 * (runDevice, runGroup, runAdhoc, retryFailed, rollout create/wave, rollback, port actions):
 *   1. OS & hardware model compatibility
 *   2. max_parallel_hosts (single batch size or largest rollout wave)
 *   3. LibreNMS scheduled maintenance requirements
 *   4. Typed confirmation (interactive or captured once at rollout creation)
 *   5. Safe dry-run bypass rules
 */
final class PolicyGuard
{
    public function evaluate(PolicyContext $ctx): PolicyDecision
    {
        $policy = $ctx->policy;
        $dryRunBypass = $ctx->dryRun
            && ! empty($policy['safe_dry_run'])
            && SemaphorePolicy::isDryRunBypassAllowed($ctx->templateId);
        $effectiveMaintMinutes = $dryRunBypass ? 0 : $ctx->maintenanceMinutes;

        $normalized = $this->normalizeDevices($ctx->devices);

        // 1. OS / model compatibility + max_parallel_hosts
        $compat = TemplatePolicyService::checkCompatibility($policy, $normalized);
        if ($compat['incompatible'] !== []) {
            $firstReason = (string) ($compat['incompatible'][0]['reason'] ?? '');
            $code = str_contains($firstReason, 'OS ')
                ? PolicyDecision::CODE_COMPAT_OS_MISMATCH
                : PolicyDecision::CODE_COMPAT_MODEL_MISMATCH;

            if (count($normalized) === 1 && $ctx->operation === PolicyContext::OP_RUN) {
                $host = $normalized[0]['hostname'];
                $msg = "Compatibility check failed for '{$host}': {$firstReason}";
            } else {
                $msg = 'Incompatible target device(s): '.implode('; ', array_map(
                    static fn (array $r): string => "{$r['hostname']} ({$r['reason']})",
                    array_slice($compat['incompatible'], 0, 5)
                ));
            }

            return PolicyDecision::deny($code, $msg, 422, ['compatibility' => $compat]);
        }

        $maxParallel = $compat['maxParallelHosts'];
        $parallelCount = $ctx->largestWaveSize !== null ? $ctx->largestWaveSize : count($normalized);
        if ($maxParallel !== null && $parallelCount > $maxParallel) {
            return PolicyDecision::deny(
                PolicyDecision::CODE_MAX_PARALLEL_EXCEEDED,
                "Selected targets ({$parallelCount}) exceed template max_parallel_hosts limit ({$maxParallel}).",
                422,
                ['compatibility' => $compat]
            );
        }

        // 2. Maintenance requirement (when caller requested maintenance enforcement)
        $maintEval = null;
        if ($ctx->enforceMaintenance) {
            $globalRequireMaint = $ctx->globalRequireMaintenance
                ?? (function_exists('config') ? (bool) config('semaphore.require_maintenance', false) : false);
            $requireMaint = $globalRequireMaint || ! empty($policy['require_maintenance']);
            $hasMaintState = false;
            $candidates = [];
            foreach ($normalized as $d) {
                if (array_key_exists('maintenance_state', $d) && $d['maintenance_state'] !== null) {
                    $hasMaintState = true;
                }
                $candidates[] = [
                    'device_id' => $d['device_id'],
                    'target' => $d['target'] !== '' ? $d['target'] : $d['hostname'],
                    'maintenance_state' => $d['maintenance_state'] ?? MaintenanceService::STATE_INACTIVE,
                ];
            }

            if ($candidates !== [] && ($hasMaintState || ! $ctx->skipMaintenanceIfNoState)) {
                $isDisruptive = ! empty($policy['requires_confirm']) || ! empty($policy['require_maintenance']);
                $maintEval = MaintenanceService::evaluateTargets(
                    $candidates,
                    $ctx->excludeInMaintenance,
                    $requireMaint,
                    $effectiveMaintMinutes,
                    $isDisruptive,
                    $dryRunBypass
                );
                if ($maintEval['blockedByUnknown']) {
                    return PolicyDecision::deny(
                        PolicyDecision::CODE_MAINTENANCE_UNKNOWN,
                        'Could not determine LibreNMS maintenance status for '.count($maintEval['unknownTargets']).' switch(es); execution blocked until maintenance state can be verified.',
                        503,
                        ['unknown_targets' => $maintEval['unknownTargets']]
                    );
                }
                if ($maintEval['eligible'] === [] && $ctx->excludeInMaintenance) {
                    return PolicyDecision::deny(
                        PolicyDecision::CODE_ALL_EXCLUDED_MAINTENANCE,
                        'All selected switches were excluded because they are currently in a LibreNMS maintenance window.',
                        422,
                        ['excluded' => $maintEval['excluded']]
                    );
                }
                if ($maintEval['blockedByRequire']) {
                    $configured = function_exists('config')
                        ? SemaphorePolicy::validateMaintenanceMinutes(config('semaphore.auto_maintenance_minutes', 0))
                        : 0;
                    $suggested = $configured > 0 ? $configured : 60;
                    $uncoveredCount = count($maintEval['uncoveredIds']);
                    $uncoveredHosts = array_values(array_map(
                        static fn (array $c): string => (string) ($c['target'] ?? ''),
                        array_filter($maintEval['eligible'], static fn (array $c): bool => in_array((int) $c['device_id'], $maintEval['uncoveredIds'], true))
                    ));
                    $msg = $uncoveredCount === 1
                        ? "LibreNMS Scheduled Maintenance required: '{$uncoveredHosts[0]}' is not in an active maintenance window. Select a Maintenance mode duration (15m–2h) or schedule maintenance in LibreNMS first."
                        : "LibreNMS Scheduled Maintenance required: {$uncoveredCount} selected switch(es) are outside an active maintenance window. Select a Maintenance mode duration (15m–2h) first.";

                    return PolicyDecision::deny(
                        PolicyDecision::CODE_MAINTENANCE_REQUIRED,
                        $msg,
                        422,
                        [
                            'error_code' => 'maintenance_required',
                            'maintenance_required' => true,
                            'suggested_maintenance_minutes' => $suggested,
                            'uncovered_count' => $uncoveredCount,
                            'uncovered_hosts' => $uncoveredHosts,
                        ]
                    );
                }
            }
        }

        // 3. Typed confirmation
        if ($ctx->requireConfirmation && ! empty($policy['requires_confirm']) && ! $dryRunBypass) {
            if (in_array($ctx->operation, [PolicyContext::OP_ROLLOUT_WAVE, PolicyContext::OP_ROLLBACK], true)) {
                $preConfirmed = ($ctx->confirmedBy !== null && trim($ctx->confirmedBy) !== '')
                    && ($ctx->confirmedAt !== null && trim($ctx->confirmedAt) !== '');
                if (! $preConfirmed) {
                    $expected = trim((string) ($ctx->confirmExpected ?? 'CONFIRM'));
                    if ($expected === '') {
                        $expected = 'CONFIRM';
                    }
                    $typed = trim((string) ($ctx->confirmText ?? ''));
                    if ($typed === '' || strcasecmp($typed, $expected) !== 0) {
                        return PolicyDecision::deny(
                            PolicyDecision::CODE_CONFIRM_MISMATCH,
                            "Confirmation required: type '{$expected}' to run '{$ctx->templateName}'.",
                            422,
                            ['confirm_expected' => $expected]
                        );
                    }
                }
            } else {
                $expected = trim((string) ($ctx->confirmExpected ?? 'CONFIRM'));
                if ($expected === '') {
                    $expected = 'CONFIRM';
                }
                $typed = trim((string) ($ctx->confirmText ?? ''));
                if ($typed === '' || strcasecmp($typed, $expected) !== 0) {
                    return PolicyDecision::deny(
                        PolicyDecision::CODE_CONFIRM_MISMATCH,
                        "Confirmation required: type '{$expected}' to run '{$ctx->templateName}'.",
                        422,
                        ['confirm_expected' => $expected]
                    );
                }
            }
        }

        return PolicyDecision::allow([
            'dry_run_bypass' => $dryRunBypass,
            'maintenance_minutes' => $effectiveMaintMinutes,
            'compatibility' => $compat,
            'maintenance' => $maintEval,
        ]);
    }

    /**
     * @param list<object|array<string,mixed>> $devices
     * @return list<array{device_id:int,hostname:string,os:string,hardware:string,target:string,maintenance_state:?string}>
     */
    private function normalizeDevices(array $devices): array
    {
        $out = [];
        foreach ($devices as $dev) {
            if (is_array($dev)) {
                $out[] = [
                    'device_id' => (int) ($dev['device_id'] ?? 0),
                    'hostname' => (string) ($dev['hostname'] ?? ''),
                    'os' => (string) ($dev['os'] ?? ''),
                    'hardware' => (string) ($dev['hardware'] ?? ''),
                    'target' => (string) ($dev['target'] ?? ($dev['hostname'] ?? '')),
                    'maintenance_state' => isset($dev['maintenance_state']) && is_string($dev['maintenance_state'])
                        ? $dev['maintenance_state']
                        : null,
                ];
            } else {
                $out[] = [
                    'device_id' => (int) ($dev->device_id ?? 0),
                    'hostname' => (string) ($dev->hostname ?? ''),
                    'os' => (string) ($dev->os ?? ''),
                    'hardware' => (string) ($dev->hardware ?? ''),
                    'target' => (string) (SemaphorePolicy::deviceTarget($dev) ?? ($dev->hostname ?? '')),
                    'maintenance_state' => null,
                ];
            }
        }

        return $out;
    }
}
