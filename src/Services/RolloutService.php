<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use App\Models\Device;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest;
use RuntimeException;

/**
 * Orchestrates Topology-Aware Automated Rolling Deployments (3.1 & 3.2):
 *   planned -> submitting -> running -> soaking -> awaiting_approval -> next wave -> completed
 * with atomic wave claiming (2.6) and unified ExecutionOrchestrator execution (2.5)
 * for device locks, idempotency, enforced pre-flight, maintenance rollback, and timeout handling.
 */
final class RolloutService
{
    public function __construct(
        private readonly RolloutStore $store,
        private readonly TaskService $tasks,
        private readonly ExecutionOrchestrator $orchestrator,
        private readonly RunRecordStore $runs,
        private readonly DeviceStateSnapshotService $snapshots,
        private readonly TopologyPlannerService $topology,
    ) {}

    /**
     * Parse wave sizes string like "10,40,150" into a validated list of positive ints.
     * @return list<int>
     */
    public static function parseWaveSizes(mixed $raw): array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $parts = explode(',', $raw);
        } else {
            return [10, 40, 150];
        }

        $out = [];
        foreach ($parts as $p) {
            if (! is_scalar($p) || ! ctype_digit(trim((string) $p)) || (int) $p < 1) {
                throw new InvalidArgumentException('Wave sizes must be positive integers separated by commas (e.g. "10,40,150").');
            }
            $out[] = min(200, (int) $p);
        }

        return $out !== [] ? $out : [10, 40, 150];
    }

    /**
     * Create a new planned rolling deployment from a topology-aware wave plan.
     *
     * @param list<array{device_id:int,hostname:string,target:string,location_id?:int,location?:string,os?:string,hardware?:string}> $devices
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function create(
        int $projectId,
        int $templateId,
        string $templateName,
        string $name,
        int $userId,
        string $username,
        array $devices,
        array $options = [],
    ): array {
        $cleanName = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $name));
        if ($cleanName === '') {
            $cleanName = "{$templateName} rollout";
        }
        $deviceIds = array_values(array_unique(array_map(static fn (array $d): int => (int) $d['device_id'], $devices)));
        if ($deviceIds === []) {
            throw new InvalidArgumentException('At least one authorized target device is required.');
        }

        $edges = $this->topology->loadTopologyEdges($deviceIds);
        $waveSizes = self::parseWaveSizes($options['wave_sizes'] ?? '10,40,150');
        $planOpts = [
            'canary_size' => max(0, min(50, (int) ($options['canary_size'] ?? 2))),
            'wave_sizes' => $waveSizes,
            'max_per_site' => max(0, min(200, (int) ($options['max_per_site'] ?? 0))),
            'leaf_first' => ! array_key_exists('leaf_first', $options) || ! empty($options['leaf_first']),
            'protect_redundant_pairs' => ! array_key_exists('protect_redundant_pairs', $options) || ! empty($options['protect_redundant_pairs']),
        ];
        $plan = TopologyPlannerService::buildPlan($devices, $edges, $planOpts);

        $waves = [];
        foreach ($plan['waves'] as $w) {
            $waves[] = [
                'index' => $w['index'],
                'label' => $w['label'],
                'tier' => $w['tier'],
                'requires_extra_approval' => $w['requires_extra_approval'],
                'status' => 'pending',
                'device_ids' => $w['device_ids'],
                'targets' => $w['targets'],
                'hostnames' => array_map(static fn (array $d): string => (string) $d['hostname'], $w['devices']),
                'task_id' => null,
                'rollback_task_id' => null,
                'maintenance_schedule_id' => null,
                'started_at' => null,
                'finished_at' => null,
                'soak_until' => null,
                'validation' => null,
                'error' => null,
            ];
        }

        $config = $planOpts + [
            'soak_minutes' => max(0, min(120, (int) ($options['soak_minutes'] ?? 0))),
            'max_failures' => max(0, min(100, (int) ($options['max_failures'] ?? 0))),
            'manual_approval' => ! empty($options['manual_approval']),
            'maintenance_minutes' => SemaphorePolicy::validateMaintenanceMinutes($options['maintenance_minutes'] ?? 0),
            'dry_run' => ! empty($options['dry_run']),
            'warnings' => $plan['warnings'],
            'protected_pairs' => $plan['protectedPairs'],
        ];

        $rollbackTpl = ! empty($options['rollback_template_id']) ? (int) $options['rollback_template_id'] : null;
        if ($rollbackTpl !== null && ! SemaphorePolicy::isTemplateAllowed($rollbackTpl)) {
            throw new InvalidArgumentException('Selected rollback template is not allowed.');
        }

        return $this->store->create([
            'project_id' => $projectId,
            'template_id' => $templateId,
            'template_name' => $templateName,
            'rollback_template_id' => $rollbackTpl,
            'name' => $cleanName,
            'user_id' => $userId,
            'username' => $username,
            'status' => 'planned',
            'current_wave' => 0,
            'total_devices' => count($deviceIds),
            'completed_devices' => 0,
            'failed_devices' => 0,
            'pause_reason' => null,
            'config' => $config,
            'waves' => $waves,
        ]);
    }

    /**
     * Advance a rollout one state-machine step (launch pending wave, poll running wave,
     * run post-flight health check, honor soak timer & approval gate, or complete).
     *
     * @return array<string,mixed>
     */
    public function advance(int $rolloutId, string $actorUsername): array
    {
        $rollout = $this->requireRollout($rolloutId);
        if (in_array($rollout['status'], ['completed', 'aborted', 'paused', 'awaiting_approval'], true)) {
            return $rollout;
        }

        $waves = $rollout['waves'];
        $idx = (int) $rollout['current_wave'];
        if (! isset($waves[$idx])) {
            return $this->store->update($rolloutId, ['status' => 'completed', 'pause_reason' => null]) ?? $rollout;
        }

        $wave = $waves[$idx];
        $cfg = $rollout['config'];

        // 1. Launch pending wave via atomic pending -> submitting claim (2.6)
        if ($wave['status'] === 'pending') {
            return $this->launchWave($rollout, $idx, $actorUsername);
        }
        if ($wave['status'] === 'submitting') {
            // Another concurrent request already claimed this wave submission.
            return $rollout;
        }

        // 2. Poll running wave task in Semaphore
        if ($wave['status'] === 'running' && ! empty($wave['task_id'])) {
            $meta = $this->tasks->taskMetadata((int) $wave['task_id'], (int) $rollout['project_id']);
            $st = strtolower((string) ($meta['status'] ?? 'running'));
            if (! SemaphorePolicy::isTerminalStatus($st)) {
                return $rollout;
            }

            $wave['finished_at'] = gmdate('c');
            if ($st !== 'success') {
                $wave['status'] = 'failed';
                $wave['error'] = "Semaphore task #{$wave['task_id']} ended with status '{$st}'.";
                $waves[$idx] = $wave;
                $newFailed = (int) $rollout['failed_devices'] + count($wave['device_ids']);
                $maxFailures = (int) ($cfg['max_failures'] ?? 0);
                $shouldPause = $newFailed > $maxFailures;

                return $this->store->update($rolloutId, [
                    'status' => $shouldPause ? 'paused' : 'running',
                    'failed_devices' => $newFailed,
                    'pause_reason' => $shouldPause
                        ? "Automatic stop: {$wave['label']} failed ({$newFailed} failed > max {$maxFailures})."
                        : null,
                    'waves' => $waves,
                ]) ?? $rollout;
            }

            // Task succeeded — run automatic post-flight validation if a before-snapshot exists
            $validation = $this->runWavePostflight((int) $rollout['project_id'], (int) $wave['task_id'], $wave['device_ids']);
            $wave['validation'] = $validation;
            if ($validation !== null && ! $validation['passed']) {
                $wave['status'] = 'validation_failed';
                $wave['error'] = "Post-flight validation failed ({$validation['failedChecks']} failed check(s)).";
                $waves[$idx] = $wave;

                return $this->store->update($rolloutId, [
                    'status' => 'paused',
                    'pause_reason' => "Automatic stop: {$wave['label']} failed post-flight LibreNMS health validation.",
                    'waves' => $waves,
                ]) ?? $rollout;
            }

            $soakMins = (int) ($cfg['soak_minutes'] ?? 0);
            if ($soakMins > 0 && isset($waves[$idx + 1])) {
                $wave['status'] = 'soaking';
                $wave['soak_until'] = gmdate('c', time() + ($soakMins * 60));
                $waves[$idx] = $wave;

                return $this->store->update($rolloutId, [
                    'status' => 'soaking',
                    'completed_devices' => (int) $rollout['completed_devices'] + count($wave['device_ids']),
                    'waves' => $waves,
                ]) ?? $rollout;
            }

            return $this->completeWaveAndTransition($rollout, $waves, $idx);
        }

        // 3. Check soak timer expiration
        if ($wave['status'] === 'soaking') {
            $until = isset($wave['soak_until']) ? strtotime((string) $wave['soak_until']) : 0;
            if ($until > time()) {
                return $rollout;
            }

            return $this->completeWaveAndTransition($rollout, $waves, $idx, false);
        }

        return $rollout;
    }

    /** Approve a rollout waiting at a manual or critical-tier wave gate and launch the next wave. */
    public function approveNextWave(int $rolloutId, string $actorUsername): array
    {
        $rollout = $this->requireRollout($rolloutId);
        if ($rollout['status'] !== 'awaiting_approval') {
            throw new InvalidArgumentException('Rollout is not awaiting approval.');
        }

        return $this->launchWave($rollout, (int) $rollout['current_wave'], $actorUsername);
    }

    public function pause(int $rolloutId, string $reason = 'Paused by operator'): array
    {
        $rollout = $this->requireRollout($rolloutId);

        return $this->store->update($rolloutId, [
            'status' => 'paused',
            'pause_reason' => substr($reason, 0, 255),
        ]) ?? $rollout;
    }

    public function resume(int $rolloutId, string $actorUsername): array
    {
        $rollout = $this->requireRollout($rolloutId);
        if ($rollout['status'] !== 'paused') {
            throw new InvalidArgumentException('Only paused rollouts can be resumed.');
        }
        $updated = $this->store->update($rolloutId, [
            'status' => 'running',
            'pause_reason' => null,
        ]) ?? $rollout;

        return $this->advance((int) $updated['id'], $actorUsername);
    }

    public function retryFailedWave(int $rolloutId, string $actorUsername): array
    {
        $rollout = $this->requireRollout($rolloutId);
        $waves = $rollout['waves'];
        $idx = (int) $rollout['current_wave'];
        if (! isset($waves[$idx]) || ! in_array($waves[$idx]['status'], ['failed', 'validation_failed'], true)) {
            throw new InvalidArgumentException('Current wave is not in a failed state.');
        }

        $waves[$idx]['status'] = 'pending';
        $waves[$idx]['error'] = null;
        $waves[$idx]['task_id'] = null;
        $updated = $this->store->update($rolloutId, [
            'status' => 'running',
            'pause_reason' => null,
            'waves' => $waves,
        ]) ?? $rollout;

        return $this->launchWave($updated, $idx, $actorUsername);
    }

    /** Trigger the configured rollback template on the current (or last executed) wave via ExecutionOrchestrator (2.5). */
    public function triggerRollback(int $rolloutId, string $actorUsername): array
    {
        $rollout = $this->requireRollout($rolloutId);
        $rbTplId = $rollout['rollback_template_id'] ?? null;
        if ($rbTplId === null || $rbTplId <= 0) {
            throw new InvalidArgumentException('No rollback template is configured for this rollout.');
        }

        $waves = $rollout['waves'];
        $idx = (int) $rollout['current_wave'];
        if (! isset($waves[$idx])) {
            throw new InvalidArgumentException('No wave available to roll back.');
        }

        $wave = $waves[$idx];
        $cfg = $rollout['config'];
        $exec = $this->orchestrator->execute(new ExecutionRequest(
            projectId: (int) $rollout['project_id'],
            template: ['id' => (int) $rbTplId, 'name' => "Rollback #{$rbTplId}", 'requiresConfirm' => true],
            targets: $wave['targets'],
            allDeviceIds: $wave['device_ids'],
            uncoveredIds: $wave['device_ids'],
            maintenanceMinutes: (int) ($cfg['maintenance_minutes'] ?? 0),
            userId: (int) $rollout['user_id'],
            username: $actorUsername,
            dryRun: false,
            note: "Rollback of rollout #{$rolloutId} ({$wave['label']})",
            scopeLabel: "rollout #{$rolloutId} rollback",
            idempotencyKey: "rollout-{$rolloutId}-wave-{$idx}-rollback",
        ));

        if ($exec['errorResponse'] !== null) {
            $errData = $exec['errorResponse']->getData(true);
            $errMsg = is_array($errData) && isset($errData['error']) ? (string) $errData['error'] : 'Rollback execution failed.';
            throw new RuntimeException($errMsg);
        }

        $waves[$idx]['rollback_task_id'] = (int) ($exec['task']['id'] ?? 0);
        $waves[$idx]['status'] = 'rolled_back';

        return $this->store->update($rolloutId, [
            'status' => 'paused',
            'pause_reason' => "Rollback task #{$waves[$idx]['rollback_task_id']} triggered for {$wave['label']}.",
            'waves' => $waves,
        ]) ?? $rollout;
    }

    /** @param array<string,mixed> $rollout @return array<string,mixed> */
    private function launchWave(array $rollout, int $idx, string $actorUsername): array
    {
        // Atomic pending -> submitting claim prevents duplicate waves during concurrent requests (2.6).
        $claimed = $this->store->claimWaveTransition((int) $rollout['id'], $idx, 'pending', 'submitting');
        if ($claimed === null) {
            return $this->store->find((int) $rollout['id']) ?? $rollout;
        }

        $waves = $claimed['waves'];
        $wave = $waves[$idx];
        $cfg = $claimed['config'];
        $projId = (int) $claimed['project_id'];
        $tplId = (int) $claimed['template_id'];
        $maintMins = (int) ($cfg['maintenance_minutes'] ?? 0);
        $dryRun = ! empty($cfg['dry_run']);
        $attempt = max(1, (int) ($wave['attempts'] ?? 1));

        // Route wave execution through the unified ExecutionOrchestrator (2.5) for full safety guarantees.
        $exec = $this->orchestrator->execute(new ExecutionRequest(
            projectId: $projId,
            template: ['id' => $tplId, 'name' => (string) ($claimed['template_name'] ?: "Template #{$tplId}"), 'requiresConfirm' => true],
            targets: $wave['targets'],
            allDeviceIds: $wave['device_ids'],
            uncoveredIds: $wave['device_ids'],
            maintenanceMinutes: $dryRun ? 0 : $maintMins,
            userId: (int) $claimed['user_id'],
            username: $actorUsername,
            dryRun: $dryRun,
            note: "Rollout #{$claimed['id']} — {$wave['label']}",
            scopeLabel: "rollout #{$claimed['id']} {$wave['label']}",
            idempotencyKey: "rollout-{$claimed['id']}-wave-{$idx}-try-{$attempt}",
        ));

        if ($exec['errorResponse'] !== null) {
            $errData = $exec['errorResponse']->getData(true);
            $errMsg = is_array($errData) && isset($errData['error']) ? (string) $errData['error'] : 'Wave submission blocked or failed.';
            $isAmbiguous = is_array($errData) && ! empty($errData['ambiguous']);
            $waves[$idx]['status'] = $isAmbiguous ? 'ambiguous_timeout' : 'failed';
            $waves[$idx]['error'] = $errMsg;

            return $this->store->update((int) $claimed['id'], [
                'status' => 'paused',
                'current_wave' => $idx,
                'pause_reason' => substr("{$wave['label']}: {$errMsg}", 0, 255),
                'waves' => $waves,
            ]) ?? $claimed;
        }

        $wave['status'] = 'running';
        $wave['task_id'] = (int) ($exec['task']['id'] ?? 0);
        $wave['run_uuid'] = $exec['runUuid'];
        $wave['maintenance_schedule_id'] = $exec['maintId'];
        $wave['started_at'] = gmdate('c');
        $waves[$idx] = $wave;

        return $this->store->update((int) $claimed['id'], [
            'status' => 'running',
            'current_wave' => $idx,
            'pause_reason' => null,
            'waves' => $waves,
        ]) ?? $claimed;
    }

    /**
     * @param array<string,mixed> $rollout
     * @param list<array<string,mixed>> $waves
     * @return array<string,mixed>
     */
    private function completeWaveAndTransition(array $rollout, array $waves, int $idx, bool $addCompleted = true): array
    {
        $waves[$idx]['status'] = 'completed';
        $completedCount = (int) $rollout['completed_devices'] + ($addCompleted ? count($waves[$idx]['device_ids']) : 0);
        $nextIdx = $idx + 1;

        if (! isset($waves[$nextIdx])) {
            // Final step: schedule LibreNMS rediscovery for all upgraded devices
            $allIds = [];
            foreach ($waves as $w) {
                foreach ($w['device_ids'] as $did) {
                    $allIds[] = (int) $did;
                }
            }
            try {
                if (class_exists(Device::class) && $allIds !== []) {
                    Device::query()->whereIn('device_id', array_values(array_unique($allIds)))->update(['last_discovered' => null]);
                }
            } catch (\Throwable) {
            }

            return $this->store->update((int) $rollout['id'], [
                'status' => 'completed',
                'current_wave' => $idx,
                'completed_devices' => $completedCount,
                'pause_reason' => null,
                'waves' => $waves,
            ]) ?? $rollout;
        }

        $cfg = $rollout['config'];
        $needsApproval = ! empty($cfg['manual_approval']) || ! empty($waves[$nextIdx]['requires_extra_approval']);

        return $this->store->update((int) $rollout['id'], [
            'status' => $needsApproval ? 'awaiting_approval' : 'running',
            'current_wave' => $nextIdx,
            'completed_devices' => $completedCount,
            'pause_reason' => $needsApproval
                ? "Awaiting approval before starting {$waves[$nextIdx]['label']} ({$waves[$nextIdx]['tier']} tier)."
                : null,
            'waves' => $waves,
        ]) ?? $rollout;
    }

    /** @param list<int> $deviceIds @return ?array<string,mixed> */
    private function runWavePostflight(int $projectId, int $taskId, array $deviceIds): ?array
    {
        $runRec = $this->runs->findByTask($projectId, $taskId);
        if ($runRec === null || empty($runRec['before_snapshot']) || ! is_array($runRec['before_snapshot'])) {
            return null;
        }
        try {
            if (! class_exists(Device::class)) {
                return null;
            }
            $devs = Device::query()->whereIn('device_id', $deviceIds)->get(['device_id', 'hostname', 'ip', 'status', 'disabled', 'os', 'version']);
            $after = $this->snapshots->captureForDevices($devs);
            $diff = DeviceStateSnapshotService::compareSnapshots($runRec['before_snapshot'], $after);
            $this->runs->saveValidation((int) $runRec['id'], $after, $diff);

            return $diff;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string,mixed> */
    private function requireRollout(int $id): array
    {
        $r = $this->store->find($id);
        if ($r === null) {
            throw new RuntimeException("Rolling deployment #{$id} not found.");
        }

        return $r;
    }
}
