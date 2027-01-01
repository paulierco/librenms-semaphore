<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use App\Models\Device;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest;
use LibreNMS\Plugins\Semaphore\DTO\PolicyContext;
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
        private readonly ?ChangeApprovalService $approvals = null,
        private readonly ?TemplatePolicyStore $policyStore = null,
    ) {}

    /**
     * Compute a deterministic SHA-256 plan_hash binding project, template, rollback template,
     * wave ordering/devices, and core execution parameters so rollout approvals cannot be altered.
     *
     * @param list<array<string,mixed>> $waves
     * @param array<string,mixed> $config
     */
    public static function computePlanHash(
        int $projectId,
        int $templateId,
        ?int $rollbackTemplateId,
        array $waves,
        array $config = [],
    ): string {
        $normWaves = [];
        foreach ($waves as $w) {
            $ids = array_values(array_unique(array_filter(
                array_map('intval', is_array($w['device_ids'] ?? null) ? $w['device_ids'] : []),
                static fn (int $id): bool => $id > 0
            )));
            sort($ids, SORT_NUMERIC);
            $normWaves[] = [
                'index' => (int) ($w['index'] ?? count($normWaves)),
                'device_ids' => $ids,
            ];
        }

        return hash('sha256', (string) json_encode([
            'project_id' => $projectId,
            'template_id' => $templateId,
            'rollback_template_id' => $rollbackTemplateId ?: null,
            'dry_run' => ! empty($config['dry_run']),
            'maintenance_minutes' => (int) ($config['maintenance_minutes'] ?? 0),
            'soak_minutes' => (int) ($config['soak_minutes'] ?? 0),
            'max_failures' => (int) ($config['max_failures'] ?? 0),
            'waves' => $normWaves,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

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
        if (empty($plan['accounting']['complete']) || $plan['accounting']['unplanned_device_ids'] !== [] || $plan['accounting']['duplicate_device_ids'] !== []) {
            throw new InvalidArgumentException('Refusing to create rolling deployment: generated wave plan is incomplete or contains duplicate devices.');
        }

        $waves = [];
        foreach ($plan['waves'] as $w) {
            $locs = array_values(array_unique(array_filter(array_map(
                static fn (array $d): string => trim((string) ($d['location'] ?? '')),
                $w['devices']
            ))));
            $waves[] = [
                'index' => $w['index'],
                'label' => $w['label'],
                'tier' => $w['tier'],
                'requires_extra_approval' => $w['requires_extra_approval'],
                'status' => 'pending',
                'device_ids' => $w['device_ids'],
                'targets' => $w['targets'],
                'hostnames' => array_map(static fn (array $d): string => (string) $d['hostname'], $w['devices']),
                'locations' => $locs,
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

        // Validate survey values for the main template (and optional rollback_survey) at creation.
        $tplMeta = null;
        $rbMeta = null;
        if (isset($options['template_survey_vars']) && is_array($options['template_survey_vars'])) {
            $tplMeta = ['name' => $templateName, 'surveyVars' => $options['template_survey_vars']];
        }
        if (isset($options['rollback_template_meta']) && is_array($options['rollback_template_meta'])) {
            $rbMeta = $options['rollback_template_meta'];
        }
        if ($tplMeta === null || ($rollbackTpl !== null && $rbMeta === null)) {
            try {
                foreach ($this->tasks->templates($projectId) as $t) {
                    if ((int) ($t['id'] ?? 0) === $templateId && $tplMeta === null) {
                        $tplMeta = $t;
                    }
                    if ($rollbackTpl !== null && (int) ($t['id'] ?? 0) === $rollbackTpl && $rbMeta === null) {
                        $rbMeta = $t;
                    }
                }
            } catch (\Throwable) {
            }
        }
        $rawSurvey = is_array($options['survey'] ?? null) ? $options['survey'] : [];
        $validatedSurvey = ($tplMeta !== null && is_array($tplMeta['surveyVars'] ?? null) && $tplMeta['surveyVars'] !== [])
            ? SemaphorePolicy::validateSurveyVars($tplMeta['surveyVars'], $rawSurvey)
            : $rawSurvey;
        $storedSurvey = ExecutionOrchestrator::sanitizeSurveyForStorage(
            is_array($tplMeta['surveyVars'] ?? null) ? $tplMeta['surveyVars'] : [],
            $validatedSurvey
        );
        if (! empty($storedSurvey['__has_secret'])) {
            throw new InvalidArgumentException('Secret survey fields cannot be persisted for multi-wave rolling deployments.');
        }
        $config['survey'] = $storedSurvey;

        $rawRbSurvey = is_array($options['rollback_survey'] ?? null) ? $options['rollback_survey'] : [];
        if ($rollbackTpl !== null && $rawRbSurvey !== []) {
            $validatedRbSurvey = ($rbMeta !== null && is_array($rbMeta['surveyVars'] ?? null) && $rbMeta['surveyVars'] !== [])
                ? SemaphorePolicy::validateSurveyVars($rbMeta['surveyVars'], $rawRbSurvey)
                : $rawRbSurvey;
            $storedRbSurvey = ExecutionOrchestrator::sanitizeSurveyForStorage(
                is_array($rbMeta['surveyVars'] ?? null) ? $rbMeta['surveyVars'] : [],
                $validatedRbSurvey
            );
            if (! empty($storedRbSurvey['__has_secret'])) {
                throw new InvalidArgumentException('Secret rollback survey fields cannot be persisted for rolling deployments.');
            }
            $config['rollback_survey'] = $storedRbSurvey;
        }

        $approvalId = ! empty($options['approval_id']) ? (int) $options['approval_id'] : null;
        $changeTicket = isset($options['change_ticket']) && is_string($options['change_ticket']) && trim($options['change_ticket']) !== ''
            ? ChangeApprovalService::validateTicketFormat($options['change_ticket'])
            : null;
        $planHash = self::computePlanHash($projectId, $templateId, $rollbackTpl, $waves, $config);

        $tplPolicy = TemplatePolicyService::resolveEffectivePolicy(
            $templateId,
            $templateName,
            $this->policyStore?->findForTemplate($projectId, $templateId)
        );
        $dryRunBypass = ! empty($config['dry_run']) && ! empty($tplPolicy['safe_dry_run']) && SemaphorePolicy::isDryRunBypassAllowed($templateId);
        $requiresApproval = ! $dryRunBypass && ! empty($tplPolicy['require_approval']);

        // Centralized PolicyGuard check at rollout creation: compatibility, largest wave <= max_parallel_hosts,
        // require_maintenance, and one-time typed confirmation (stored as confirmed_by/confirmed_at).
        $largestWave = 0;
        foreach ($waves as $w) {
            $largestWave = max($largestWave, count($w['device_ids']));
        }
        $guard = new PolicyGuard();
        $confirmText = isset($options['confirm_text']) && is_string($options['confirm_text']) ? trim($options['confirm_text']) : null;
        $confirmExpected = isset($options['confirm_expected']) && is_string($options['confirm_expected']) && trim($options['confirm_expected']) !== ''
            ? trim($options['confirm_expected'])
            : $cleanName;
        $preConfirmedBy = isset($options['confirmed_by']) && is_string($options['confirmed_by']) && trim($options['confirmed_by']) !== ''
            ? trim($options['confirmed_by'])
            : null;
        $preConfirmedAt = isset($options['confirmed_at']) && is_string($options['confirmed_at']) && trim($options['confirmed_at']) !== ''
            ? trim($options['confirmed_at'])
            : null;

        $mainDecision = $guard->evaluate(new PolicyContext(
            templateId: $templateId,
            templateName: $templateName,
            policy: $tplPolicy,
            devices: $devices,
            operation: PolicyContext::OP_ROLLOUT_WAVE,
            dryRun: ! empty($config['dry_run']),
            maintenanceMinutes: (int) $config['maintenance_minutes'],
            confirmText: $confirmText,
            confirmExpected: $confirmExpected,
            survey: $config['survey'],
            confirmedBy: $preConfirmedBy,
            confirmedAt: $preConfirmedAt,
            largestWaveSize: $largestWave,
        ));
        if (! $mainDecision->allowed) {
            throw new InvalidArgumentException($mainDecision->message);
        }

        // Check rollback template compatibility against all rollout devices at creation time.
        if ($rollbackTpl !== null) {
            $rbName = is_array($rbMeta) && ! empty($rbMeta['name']) ? (string) $rbMeta['name'] : "Rollback #{$rollbackTpl}";
            $rbPolicy = TemplatePolicyService::resolveEffectivePolicy(
                $rollbackTpl,
                $rbName,
                $this->policyStore?->findForTemplate($projectId, $rollbackTpl)
            );
            $rbDecision = $guard->evaluate(new PolicyContext(
                templateId: $rollbackTpl,
                templateName: $rbName,
                policy: $rbPolicy,
                devices: $devices,
                operation: PolicyContext::OP_ROLLBACK,
                dryRun: false,
                maintenanceMinutes: (int) $config['maintenance_minutes'],
                largestWaveSize: $largestWave,
                requireConfirmation: false,
            ));
            if (! $rbDecision->allowed) {
                throw new InvalidArgumentException("Rollback template '{$rbName}': {$rbDecision->message}");
            }
        }

        $confirmedBy = $preConfirmedBy;
        $confirmedAt = $preConfirmedAt;
        if (! empty($tplPolicy['requires_confirm']) && ! $dryRunBypass && $confirmedBy === null) {
            $confirmedBy = $username;
            $confirmedAt = gmdate('Y-m-d H:i:s');
        }

        $approvalSvc = $this->approvals;
        if ($approvalSvc === null && ($approvalId !== null || $requiresApproval) && class_exists(ChangeApprovalService::class)) {
            $approvalSvc = new ChangeApprovalService();
        }

        if ($requiresApproval && $approvalId === null) {
            throw new InvalidArgumentException('An approved rollout change approval (bound to this rollout plan_hash) is required before creating this rolling deployment.');
        }

        if ($approvalId !== null && $approvalSvc !== null) {
            $approvalRec = $approvalSvc->find($approvalId);
            $check = ChangeApprovalService::validateRolloutApproval(
                $approvalRec,
                $projectId,
                $templateId,
                $deviceIds,
                $planHash,
                $userId,
            );
            if (! $check['valid']) {
                throw new InvalidArgumentException($check['reason']);
            }
        }

        $created = $this->store->create([
            'project_id' => $projectId,
            'template_id' => $templateId,
            'template_name' => $templateName,
            'rollback_template_id' => $rollbackTpl,
            'name' => $cleanName,
            'user_id' => $userId,
            'approval_id' => $approvalId,
            'change_ticket' => $changeTicket,
            'plan_hash' => $planHash,
            'username' => $username,
            'confirmed_by' => $confirmedBy,
            'confirmed_at' => $confirmedAt,
            'status' => 'planned',
            'current_wave' => 0,
            'total_devices' => count($deviceIds),
            'completed_devices' => 0,
            'failed_devices' => 0,
            'pause_reason' => null,
            'config' => $config,
            'waves' => $waves,
        ]);

        // Atomically claim the rollout approval ONCE (`approved` -> `in_use` linked to rollout_id) so it can never be replayed.
        if ($approvalId !== null && $approvalSvc !== null) {
            $claimed = $approvalSvc->claimForRollout(
                $approvalId,
                (int) $created['id'],
                $projectId,
                $templateId,
                $deviceIds,
                $planHash,
                $userId,
            );
            if (! $claimed) {
                $this->store->delete((int) $created['id']);
                throw new InvalidArgumentException("Rollout approval #{$approvalId} could not be claimed (already used, expired, or mismatched).");
            }
        }

        return $created;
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
            $counters = self::computeDeviceCounters($waves);

            return $this->store->update($rolloutId, [
                'status' => 'completed',
                'completed_devices' => $counters['completed'],
                'failed_devices' => $counters['failed'],
                'pause_reason' => null,
            ]) ?? $rollout;
        }

        $wave = $waves[$idx];
        $cfg = $rollout['config'];

        // 1. Launch pending wave via atomic pending -> submitting claim (2.6)
        // Enforce site-level change calendar windows before launching (4.9)
        if ($wave['status'] === 'pending') {
            $calCheck = $this->checkWaveSiteCalendars($rollout, $wave);
            if (! $calCheck['allowed']) {
                return $this->store->update($rolloutId, [
                    'pause_reason' => substr("Waiting for site window: {$calCheck['reason']}", 0, 255),
                ]) ?? $rollout;
            }

            return $this->launchWave($rollout, $idx, $actorUsername);
        }
        if ($wave['status'] === 'submitting') {
            // Another concurrent request already claimed this wave submission.
            return $rollout;
        }

        // 1b. Poll in-flight rollback task & run rollback post-flight validation (2.10)
        if ($wave['status'] === 'rollback_running' && ! empty($wave['rollback_task_id'])) {
            $meta = $this->tasks->taskMetadata((int) $wave['rollback_task_id'], (int) $rollout['project_id']);
            $st = strtolower((string) ($meta['status'] ?? 'running'));
            if (! SemaphorePolicy::isTerminalStatus($st)) {
                return $rollout;
            }

            $wave['rollback_finished_at'] = gmdate('c');
            $this->releaseWaveLocks((int) $rollout['project_id'], (int) $wave['rollback_task_id'], $st);
            if ($st !== 'success') {
                $wave['status'] = 'rollback_failed';
                $wave['error'] = "Rollback task #{$wave['rollback_task_id']} ended with status '{$st}'.";
                $waves[$idx] = $wave;
                $counters = self::computeDeviceCounters($waves);

                return $this->store->update($rolloutId, [
                    'status' => 'paused',
                    'completed_devices' => $counters['completed'],
                    'failed_devices' => $counters['failed'],
                    'pause_reason' => "Rollback failed for {$wave['label']} (task #{$wave['rollback_task_id']} {$st}).",
                    'waves' => $waves,
                ]) ?? $rollout;
            }

            $rbValidation = $this->runWavePostflight((int) $rollout['project_id'], (int) $wave['rollback_task_id'], $wave['device_ids']);
            $wave['rollback_validation'] = $rbValidation;
            if ($rbValidation === null || ! $rbValidation['passed']) {
                $wave['status'] = 'rollback_failed';
                $wave['error'] = $rbValidation === null
                    ? 'Rollback post-flight LibreNMS health validation unavailable.'
                    : "Rollback post-flight validation failed ({$rbValidation['failedChecks']} failed check(s)).";
                $waves[$idx] = $wave;
                $counters = self::computeDeviceCounters($waves);

                return $this->store->update($rolloutId, [
                    'status' => 'paused',
                    'completed_devices' => $counters['completed'],
                    'failed_devices' => $counters['failed'],
                    'pause_reason' => "Rollback validation failed/unavailable for {$wave['label']}.",
                    'waves' => $waves,
                ]) ?? $rollout;
            }

            $wave['status'] = 'rolled_back';
            $wave['error'] = null;
            $waves[$idx] = $wave;
            $counters = self::computeDeviceCounters($waves);

            return $this->store->update($rolloutId, [
                'status' => 'paused',
                'completed_devices' => $counters['completed'],
                'failed_devices' => $counters['failed'],
                'pause_reason' => "Rollback completed and validated for {$wave['label']} (task #{$wave['rollback_task_id']}).",
                'waves' => $waves,
            ]) ?? $rollout;
        }

        // 2. Poll running wave task in Semaphore
        if ($wave['status'] === 'running' && ! empty($wave['task_id'])) {
            $meta = $this->tasks->taskMetadata((int) $wave['task_id'], (int) $rollout['project_id']);
            $st = strtolower((string) ($meta['status'] ?? 'running'));
            if (! SemaphorePolicy::isTerminalStatus($st)) {
                return $rollout;
            }

            $wave['finished_at'] = gmdate('c');
            $this->releaseWaveLocks((int) $rollout['project_id'], (int) $wave['task_id'], $st);
            if ($st !== 'success') {
                $wave['status'] = 'failed';
                $wave['error'] = "Semaphore task #{$wave['task_id']} ended with status '{$st}'.";
                $waves[$idx] = $wave;
                $counters = self::computeDeviceCounters($waves);
                $newFailed = $counters['failed'];
                $maxFailures = (int) ($cfg['max_failures'] ?? 0);
                if ($newFailed > $maxFailures) {
                    return $this->store->update($rolloutId, [
                        'status' => 'paused',
                        'completed_devices' => $counters['completed'],
                        'failed_devices' => $newFailed,
                        'pause_reason' => "Automatic stop: {$wave['label']} failed ({$newFailed} failed > max {$maxFailures}).",
                        'waves' => $waves,
                    ]) ?? $rollout;
                }

                // Failed within allowed threshold — transition cleanly to next wave instead of sticking (2.9)
                return $this->transitionAfterWave($rollout, $waves, $idx);
            }

            // Task succeeded — run automatic post-flight validation; fail closed when unavailable on non-dry-run (2.11)
            $safeDryRun = ! empty($cfg['dry_run']) && SemaphorePolicy::isDryRunBypassAllowed((int) $rollout['template_id']);
            $validation = $this->runWavePostflight((int) $rollout['project_id'], (int) $wave['task_id'], $wave['device_ids']);
            $wave['validation'] = $validation;
            if (! $safeDryRun && $validation === null) {
                $wave['status'] = 'validation_unavailable';
                $wave['error'] = 'Post-flight LibreNMS health validation unavailable (missing snapshot or capture error).';
                $waves[$idx] = $wave;
                $counters = self::computeDeviceCounters($waves);

                return $this->store->update($rolloutId, [
                    'status' => 'paused',
                    'completed_devices' => $counters['completed'],
                    'failed_devices' => $counters['failed'],
                    'pause_reason' => "Automatic stop: {$wave['label']} post-flight validation unavailable.",
                    'waves' => $waves,
                ]) ?? $rollout;
            }
            if ($validation !== null && ! $validation['passed']) {
                $wave['status'] = 'validation_failed';
                $wave['error'] = "Post-flight validation failed ({$validation['failedChecks']} failed check(s)).";
                $waves[$idx] = $wave;
                $counters = self::computeDeviceCounters($waves);

                return $this->store->update($rolloutId, [
                    'status' => 'paused',
                    'completed_devices' => $counters['completed'],
                    'failed_devices' => $counters['failed'],
                    'pause_reason' => "Automatic stop: {$wave['label']} failed post-flight LibreNMS health validation.",
                    'waves' => $waves,
                ]) ?? $rollout;
            }

            $soakMins = (int) ($cfg['soak_minutes'] ?? 0);
            if ($soakMins > 0 && isset($waves[$idx + 1])) {
                $wave['status'] = 'soaking';
                $wave['soak_until'] = gmdate('c', time() + ($soakMins * 60));
                $waves[$idx] = $wave;
                $counters = self::computeDeviceCounters($waves);

                return $this->store->update($rolloutId, [
                    'status' => 'soaking',
                    'completed_devices' => $counters['completed'],
                    'failed_devices' => $counters['failed'],
                    'waves' => $waves,
                ]) ?? $rollout;
            }

            $waves[$idx]['status'] = 'completed';

            return $this->transitionAfterWave($rollout, $waves, $idx);
        }

        // 3. Check soak timer expiration
        if ($wave['status'] === 'soaking') {
            $until = isset($wave['soak_until']) ? strtotime((string) $wave['soak_until']) : 0;
            if ($until > time()) {
                return $rollout;
            }

            $waves[$idx]['status'] = 'completed';

            return $this->transitionAfterWave($rollout, $waves, $idx);
        }

        // 4. Explicit handling if current wave is already in a terminal non-progressing state (2.9)
        if (in_array($wave['status'], ['failed', 'validation_failed', 'validation_unavailable', 'rolled_back', 'rollback_failed', 'ambiguous_timeout'], true)) {
            $counters = self::computeDeviceCounters($waves);

            return $this->store->update($rolloutId, [
                'status' => 'paused',
                'completed_devices' => $counters['completed'],
                'failed_devices' => $counters['failed'],
                'pause_reason' => "Paused: {$wave['label']} is in '{$wave['status']}' state — retry, skip, rollback, or abort.",
                'waves' => $waves,
            ]) ?? $rollout;
        }

        return $rollout;
    }

    /**
     * Approve a rollout waiting at a manual or critical-tier wave gate and launch the next wave (#7).
     * Enforces separation of duties (creator cannot self-approve) and RBAC approve_changes when enabled.
     */
    public function approveNextWave(int $rolloutId, string $actorUsername, int $actorUserId = 0, bool $isAdmin = false): array
    {
        $rollout = $this->requireRollout($rolloutId);
        if ($rollout['status'] !== 'awaiting_approval') {
            throw new InvalidArgumentException('Rollout is not awaiting approval.');
        }
        if ($actorUserId > 0 && $actorUserId === (int) ($rollout['user_id'] ?? 0)) {
            throw new InvalidArgumentException('Separation of duties: rollout creator cannot self-approve their own wave.');
        }
        if (! $isAdmin && (bool) config('semaphore.rbac_enabled', false)) {
            $rbac = new AutomationRbacService();
            $roleRec = $actorUserId > 0 ? $rbac->findForUser($actorUserId) : null;
            if ($roleRec === null || AutomationRbacService::evaluate($roleRec['role'], 'approve_changes')['decision'] !== 'allow') {
                throw new InvalidArgumentException('Your automation role is not permitted to approve rollout waves.');
            }
        }

        return $this->launchWave($rollout, (int) $rollout['current_wave'], $actorUsername, $actorUserId);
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

        $waves = $rollout['waves'];
        $idx = (int) $rollout['current_wave'];
        $waveStatus = (string) ($waves[$idx]['status'] ?? 'pending');
        if (in_array($waveStatus, ['failed', 'validation_failed', 'validation_unavailable', 'rolled_back', 'rollback_failed', 'ambiguous_timeout'], true)) {
            throw new InvalidArgumentException("Current wave is '{$waveStatus}' — use Retry wave, Skip wave, Rollback, or Abort instead of Resume.");
        }

        $targetStatus = $waveStatus === 'rollback_running' ? 'rollback_running' : 'running';
        $updated = $this->store->update($rolloutId, [
            'status' => $targetStatus,
            'pause_reason' => null,
        ]) ?? $rollout;

        return $this->advance((int) $updated['id'], $actorUsername);
    }

    public function retryFailedWave(int $rolloutId, string $actorUsername): array
    {
        $rollout = $this->requireRollout($rolloutId);
        $waves = $rollout['waves'];
        $idx = (int) $rollout['current_wave'];
        if (! isset($waves[$idx]) || ! in_array($waves[$idx]['status'], ['failed', 'validation_failed', 'validation_unavailable', 'rolled_back', 'rollback_failed'], true)) {
            throw new InvalidArgumentException('Current wave is not in a retryable failed state.');
        }

        $waves[$idx]['attempts'] = max(1, (int) ($waves[$idx]['attempts'] ?? 1)) + 1;
        $waves[$idx]['status'] = 'pending';
        $waves[$idx]['error'] = null;
        $waves[$idx]['task_id'] = null;
        $waves[$idx]['validation'] = null;
        $counters = self::computeDeviceCounters($waves);

        $updated = $this->store->update($rolloutId, [
            'status' => 'running',
            'completed_devices' => $counters['completed'],
            'failed_devices' => $counters['failed'],
            'pause_reason' => null,
            'waves' => $waves,
        ]) ?? $rollout;

        return $this->launchWave($updated, $idx, $actorUsername);
    }

    /** Explicitly skip a failed/rolled-back wave and transition cleanly to the next wave or completion (2.9). */
    public function skipFailedWave(int $rolloutId, string $actorUsername): array
    {
        $rollout = $this->requireRollout($rolloutId);
        if (in_array($rollout['status'], ['completed', 'aborted'], true)) {
            throw new InvalidArgumentException('Cannot skip a wave on a completed or aborted rollout.');
        }

        $waves = $rollout['waves'];
        $idx = (int) $rollout['current_wave'];
        if (! isset($waves[$idx]) || ! in_array($waves[$idx]['status'], ['failed', 'validation_failed', 'validation_unavailable', 'rolled_back', 'rollback_failed'], true)) {
            throw new InvalidArgumentException('Current wave is not in a skippable failed state.');
        }

        $waves[$idx]['status'] = 'skipped';
        $waves[$idx]['skipped_by'] = $actorUsername;
        $waves[$idx]['finished_at'] = gmdate('c');

        return $this->transitionAfterWave($rollout, $waves, $idx);
    }

    /** Permanently abort a rolling deployment and mark remaining pending waves as aborted (2.9). */
    public function abort(int $rolloutId, string $actorUsername): array
    {
        $rollout = $this->requireRollout($rolloutId);
        if ($rollout['status'] === 'completed') {
            throw new InvalidArgumentException('Completed rollouts cannot be aborted.');
        }

        $waves = $rollout['waves'];
        foreach ($waves as $i => $w) {
            if (($w['status'] ?? '') === 'pending') {
                $waves[$i]['status'] = 'aborted';
            }
        }
        $counters = self::computeDeviceCounters($waves);

        if (! empty($rollout['approval_id'])) {
            $approvalSvc = $this->approvals ?? (class_exists(ChangeApprovalService::class) ? new ChangeApprovalService() : null);
            $approvalSvc?->completeRolloutApproval((int) $rollout['approval_id'], $rolloutId, 'cancelled');
        }

        return $this->store->update($rolloutId, [
            'status' => 'aborted',
            'completed_devices' => $counters['completed'],
            'failed_devices' => $counters['failed'],
            'pause_reason' => substr("Aborted by {$actorUsername}", 0, 255),
            'waves' => $waves,
        ]) ?? $rollout;
    }

    /**
     * Trigger the configured rollback template on the current wave via ExecutionOrchestrator (2.5 & 2.10).
     * Transitions wave to `rollback_running` (NOT `rolled_back`); `advance()` polls task completion and
     * runs post-flight validation before marking `rolled_back` or `rollback_failed`.
     */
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
        $ownerErr = $this->verifyOwnerStillAuthorized((int) $rollout['user_id'], $wave['device_ids']);
        if ($ownerErr !== null) {
            throw new RuntimeException("Rollback blocked: {$ownerErr}");
        }

        $rbAttempt = max(0, (int) ($wave['rollback_attempts'] ?? 0)) + 1;
        $rbSurvey = is_array($cfg['rollback_survey'] ?? null) ? $cfg['rollback_survey'] : [];
        $waves[$idx]['status'] = 'rollback_pending';
        $waves[$idx]['rollback_attempts'] = $rbAttempt;
        $this->store->update($rolloutId, ['waves' => $waves]);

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
            survey: $rbSurvey,
            changeTicket: isset($rollout['change_ticket']) && is_string($rollout['change_ticket']) && trim($rollout['change_ticket']) !== '' ? trim($rollout['change_ticket']) : null,
            approvalId: ! empty($rollout['approval_id']) ? (int) $rollout['approval_id'] : null,
            idempotencyKey: "rollout-{$rolloutId}-wave-{$idx}-rollback-{$rbAttempt}",
            rolloutId: $rolloutId,
            rolloutPlanHash: isset($rollout['plan_hash']) ? (string) $rollout['plan_hash'] : null,
            operation: PolicyContext::OP_ROLLBACK,
            confirmedBy: isset($rollout['confirmed_by']) ? (string) $rollout['confirmed_by'] : null,
            confirmedAt: isset($rollout['confirmed_at']) ? (string) $rollout['confirmed_at'] : null,
        ));

        if ($exec['errorResponse'] !== null) {
            $errData = $exec['errorResponse']->getData(true);
            $errMsg = is_array($errData) && isset($errData['error']) ? (string) $errData['error'] : 'Rollback execution failed.';
            $waves[$idx]['status'] = 'rollback_failed';
            $waves[$idx]['error'] = $errMsg;
            $this->store->update($rolloutId, [
                'status' => 'paused',
                'pause_reason' => substr("Rollback trigger failed for {$wave['label']}: {$errMsg}", 0, 255),
                'waves' => $waves,
            ]);
            throw new RuntimeException($errMsg);
        }

        $waves[$idx]['rollback_task_id'] = (int) ($exec['task']['id'] ?? 0);
        $waves[$idx]['rollback_started_at'] = gmdate('c');
        $waves[$idx]['status'] = 'rollback_running';
        $waves[$idx]['error'] = null;

        return $this->store->update($rolloutId, [
            'status' => 'rollback_running',
            'pause_reason' => "Rollback task #{$waves[$idx]['rollback_task_id']} running for {$wave['label']} — awaiting completion and validation.",
            'waves' => $waves,
        ]) ?? $rollout;
    }

    /**
     * Compute deduplicated unique device counters across all waves (2.14).
     * Retrying a failed wave never inflates `failed_devices`, and recovering a wave
     * removes its device IDs from the failed set.
     *
     * @param list<array<string,mixed>> $waves
     * @return array{completed:int,failed:int,completed_ids:list<int>,failed_ids:list<int>}
     */
    public static function computeDeviceCounters(array $waves): array
    {
        $completedMap = [];
        $failedMap = [];

        foreach ($waves as $w) {
            $st = (string) ($w['status'] ?? 'pending');
            $ids = is_array($w['device_ids'] ?? null) ? $w['device_ids'] : [];
            if (in_array($st, ['completed', 'soaking'], true)) {
                foreach ($ids as $id) {
                    $completedMap[(int) $id] = true;
                }
            } elseif (in_array($st, ['failed', 'validation_failed', 'validation_unavailable', 'rollback_failed'], true)) {
                foreach ($ids as $id) {
                    $failedMap[(int) $id] = true;
                }
            }
        }

        // Any device that ultimately succeeded is no longer counted as failed.
        foreach (array_keys($completedMap) as $cid) {
            unset($failedMap[$cid]);
        }

        $completedIds = array_map('intval', array_keys($completedMap));
        $failedIds = array_map('intval', array_keys($failedMap));

        return [
            'completed' => count($completedIds),
            'failed' => count($failedIds),
            'completed_ids' => $completedIds,
            'failed_ids' => $failedIds,
        ];
    }

    /** @param array<string,mixed> $rollout @return array<string,mixed> */
    private function launchWave(array $rollout, int $idx, string $actorUsername, int $actorUserId = 0): array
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
        $effectiveUserId = $actorUserId > 0 ? $actorUserId : (int) $claimed['user_id'];

        // Re-check that the acting user still exists, is enabled, and retains update permission on wave devices (v0.37.0).
        $ownerErr = $this->verifyOwnerStillAuthorized($effectiveUserId, $wave['device_ids']);
        if ($ownerErr !== null) {
            $waves[$idx]['status'] = 'pending';
            $waves[$idx]['error'] = $ownerErr;

            return $this->store->update((int) $claimed['id'], [
                'status' => 'paused',
                'current_wave' => $idx,
                'pause_reason' => substr("Paused {$wave['label']}: {$ownerErr}", 0, 255),
                'waves' => $waves,
            ]) ?? $claimed;
        }

        // Route wave execution through the unified ExecutionOrchestrator (2.5) for full safety guarantees.
        $calCheck = $this->checkWaveSiteCalendars($claimed, $wave);
        if (! $calCheck['allowed']) {
            $waves[$idx]['status'] = 'pending';
            $waves[$idx]['error'] = $calCheck['reason'];

            return $this->store->update((int) $claimed['id'], [
                'status' => 'paused',
                'current_wave' => $idx,
                'pause_reason' => substr("Site change calendar blocked {$wave['label']}: {$calCheck['reason']}", 0, 255),
                'waves' => $waves,
            ]) ?? $claimed;
        }

        $waveSurvey = is_array($cfg['survey'] ?? null) ? $cfg['survey'] : [];
        $exec = $this->orchestrator->execute(new ExecutionRequest(
            projectId: $projId,
            template: ['id' => $tplId, 'name' => (string) ($claimed['template_name'] ?: "Template #{$tplId}"), 'requiresConfirm' => true],
            targets: $wave['targets'],
            allDeviceIds: $wave['device_ids'],
            uncoveredIds: $wave['device_ids'],
            maintenanceMinutes: $dryRun ? 0 : $maintMins,
            userId: $effectiveUserId,
            username: $actorUsername,
            dryRun: $dryRun,
            note: "Rollout #{$claimed['id']} — {$wave['label']}",
            scopeLabel: "rollout #{$claimed['id']} {$wave['label']}",
            survey: $waveSurvey,
            changeTicket: isset($claimed['change_ticket']) && is_string($claimed['change_ticket']) && trim($claimed['change_ticket']) !== '' ? trim($claimed['change_ticket']) : null,
            approvalId: ! empty($claimed['approval_id']) ? (int) $claimed['approval_id'] : null,
            idempotencyKey: "rollout-{$claimed['id']}-wave-{$idx}-try-{$attempt}",
            rolloutId: (int) $claimed['id'],
            rolloutPlanHash: isset($claimed['plan_hash']) ? (string) $claimed['plan_hash'] : null,
            operation: PolicyContext::OP_ROLLOUT_WAVE,
            confirmedBy: isset($claimed['confirmed_by']) ? (string) $claimed['confirmed_by'] : null,
            confirmedAt: isset($claimed['confirmed_at']) ? (string) $claimed['confirmed_at'] : null,
        ));

        if ($exec['errorResponse'] !== null) {
            $errData = $exec['errorResponse']->getData(true);
            $errMsg = is_array($errData) && isset($errData['error']) ? (string) $errData['error'] : 'Wave submission blocked or failed.';
            $errCode = is_array($errData) && isset($errData['error_code']) ? (string) $errData['error_code'] : null;
            $isAmbiguous = is_array($errData) && ! empty($errData['ambiguous']);
            $isPolicyBlock = $errCode !== null && in_array($errCode, [
                \LibreNMS\Plugins\Semaphore\DTO\PolicyDecision::CODE_COMPAT_OS_MISMATCH,
                \LibreNMS\Plugins\Semaphore\DTO\PolicyDecision::CODE_COMPAT_MODEL_MISMATCH,
                \LibreNMS\Plugins\Semaphore\DTO\PolicyDecision::CODE_MAX_PARALLEL_EXCEEDED,
                \LibreNMS\Plugins\Semaphore\DTO\PolicyDecision::CODE_MAINTENANCE_REQUIRED,
                \LibreNMS\Plugins\Semaphore\DTO\PolicyDecision::CODE_MAINTENANCE_UNKNOWN,
                \LibreNMS\Plugins\Semaphore\DTO\PolicyDecision::CODE_CONFIRM_MISMATCH,
            ], true);
            $waves[$idx]['status'] = $isPolicyBlock ? 'pending' : ($isAmbiguous ? 'ambiguous_timeout' : 'failed');
            $waves[$idx]['error'] = $errMsg;
            if ($errCode !== null) {
                $waves[$idx]['error_code'] = $errCode;
            }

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
    private function transitionAfterWave(array $rollout, array $waves, int $idx): array
    {
        $counters = self::computeDeviceCounters($waves);
        $nextIdx = $idx + 1;

        if (! isset($waves[$nextIdx])) {
            // Final step: schedule LibreNMS rediscovery for all successfully upgraded devices
            $allIds = $counters['completed_ids'];
            try {
                if (class_exists(Device::class) && $allIds !== []) {
                    Device::query()->whereIn('device_id', $allIds)->update(['last_discovered' => null]);
                }
            } catch (\Throwable) {
            }

            if (! empty($rollout['approval_id'])) {
                $approvalSvc = $this->approvals ?? (class_exists(ChangeApprovalService::class) ? new ChangeApprovalService() : null);
                $approvalSvc?->completeRolloutApproval((int) $rollout['approval_id'], (int) $rollout['id'], 'executed');
            }

            return $this->store->update((int) $rollout['id'], [
                'status' => 'completed',
                'current_wave' => $idx,
                'completed_devices' => $counters['completed'],
                'failed_devices' => $counters['failed'],
                'pause_reason' => null,
                'waves' => $waves,
            ]) ?? $rollout;
        }

        $cfg = $rollout['config'];
        $needsApproval = ! empty($cfg['manual_approval']) || ! empty($waves[$nextIdx]['requires_extra_approval']);

        return $this->store->update((int) $rollout['id'], [
            'status' => $needsApproval ? 'awaiting_approval' : 'running',
            'current_wave' => $nextIdx,
            'completed_devices' => $counters['completed'],
            'failed_devices' => $counters['failed'],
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
            $devs = Device::query()->whereIn('device_id', $deviceIds)->get(['device_id', 'hostname', 'ip', 'status', 'disabled', 'os', 'version', 'last_polled']);
            $after = $this->snapshots->captureForDevices($devs);
            $diff = DeviceStateSnapshotService::compareSnapshots($runRec['before_snapshot'], $after);
            $this->runs->saveValidation((int) $runRec['id'], $after, $diff);

            return $diff;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Persistent background deployment controller tick (Section 4.10):
     * Advances all active rollouts (running / soaking / rollback_running) even when no
     * operator browser is open, and reconciles waves interrupted mid-submission by a
     * server restart or session drop.
     *
     * @return array{checked:int,advanced:int,reconciled:int,errors:list<string>}
     */
    public function reconcileActiveRollouts(string $actorUsername = 'scheduler'): array
    {
        $active = $this->store->activeRollouts(50);
        $summary = ['checked' => count($active), 'advanced' => 0, 'reconciled' => 0, 'errors' => []];

        foreach ($active as $rollout) {
            $id = (int) ($rollout['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            try {
                // Reconcile any wave stuck in `submitting` after an unexpected server restart
                $waves = $rollout['waves'];
                $idx = (int) $rollout['current_wave'];
                if (isset($waves[$idx]) && ($waves[$idx]['status'] ?? '') === 'submitting') {
                    if ($this->reconcileSubmittingWave($rollout, $idx)) {
                        $summary['reconciled']++;
                    }
                }

                $this->advance($id, $actorUsername);
                $summary['advanced']++;
            } catch (\Throwable $e) {
                $summary['errors'][] = "Rollout #{$id}: {$e->getMessage()}";
            }
        }

        return $summary;
    }

    /**
     * Reconcile a wave left in `submitting` after a crash/restart using RunRecordStore idempotency.
     *
     * @param array<string,mixed> $rollout
     */
    private function reconcileSubmittingWave(array $rollout, int $idx): bool
    {
        $waves = $rollout['waves'];
        $wave = $waves[$idx];
        $attempt = max(1, (int) ($wave['attempts'] ?? 1));
        $idempKey = "rollout-{$rollout['id']}-wave-{$idx}-try-{$attempt}";
        $existing = $this->runs->findByIdempotencyKey((int) $rollout['project_id'], (int) $rollout['user_id'], $idempKey);

        if ($existing !== null && ! empty($existing['task_id'])) {
            $waves[$idx]['status'] = 'running';
            $waves[$idx]['task_id'] = (int) $existing['task_id'];
            $waves[$idx]['run_uuid'] = $existing['run_uuid'];
            $waves[$idx]['maintenance_schedule_id'] = $existing['maintenance_schedule_id'];
            $this->store->update((int) $rollout['id'], ['waves' => $waves, 'pause_reason' => null]);

            return true;
        }

        if ($existing !== null && ($existing['status'] ?? '') === 'ambiguous_timeout') {
            $waves[$idx]['status'] = 'ambiguous_timeout';
            $waves[$idx]['error'] = 'Submission timed out before restart — reconcile in Semaphore before retrying.';
            $this->store->update((int) $rollout['id'], [
                'status' => 'paused',
                'pause_reason' => "Reconciled after restart: {$wave['label']} is in ambiguous_timeout.",
                'waves' => $waves,
            ]);

            return true;
        }

        // Mark run record terminal and release its device lock lease so retries/rollbacks aren't blocked (#13).
        $updatedTs = strtotime((string) ($rollout['updated_at'] ?? '')) ?: 0;
        if ($updatedTs > 0 && (time() - $updatedTs) > 300) {
            $waves[$idx]['status'] = 'failed';
            $waves[$idx]['error'] = 'Wave submission was interrupted by a server restart before Semaphore responded.';
            $this->store->update((int) $rollout['id'], [
                'status' => 'paused',
                'pause_reason' => "Reconciled after restart: {$wave['label']} interrupted during submission — review and retry.",
                'waves' => $waves,
            ]);

            return true;
        }

        return false;
    }

    /**
     * Evaluate Site-Level Change Calendar rules for all locations in a wave (4.9).
     *
     * @param array<string,mixed> $rollout
     * @param array<string,mixed> $wave
     * @return array{allowed:bool,reason:string}
     */
    private function checkWaveSiteCalendars(array $rollout, array $wave): array
    {
        $cfg = $rollout['config'];
        $emergencyOverride = ! empty($cfg['emergency_override']);
        $overrideReason = trim((string) ($cfg['emergency_override_reason'] ?? ''));
        $locations = is_array($wave['locations'] ?? null) ? $wave['locations'] : [];
        if ($locations === []) {
            return ['allowed' => true, 'reason' => 'No location tags on wave.'];
        }

        try {
            $cal = new SiteCalendarService();
            $rules = $cal->all();
            if ($rules === []) {
                return ['allowed' => true, 'reason' => 'No site calendars configured.'];
            }
            foreach ($locations as $loc) {
                $rule = SiteCalendarService::matchRule((string) $loc, $rules);
                if ($rule === null) {
                    continue;
                }
                $eval = SiteCalendarService::evaluateWindow((string) $loc, $rule, null, 0, 0, $emergencyOverride, $overrideReason);
                if (! $eval['allowed']) {
                    return ['allowed' => false, 'reason' => $eval['reason']];
                }
            }
        } catch (\Throwable $e) {
            return ['allowed' => false, 'reason' => 'Site change calendar check unavailable — failing closed: '.$e->getMessage()];
        }

        return ['allowed' => true, 'reason' => 'Within site maintenance windows.'];
    }

    /**
     * Mark a wave/rollback run record terminal and immediately release its DeviceLockService lease (#13).
     */
    private function releaseWaveLocks(int $projectId, int $taskId, string $terminalStatus): void
    {
        try {
            $runRec = $this->runs->findByTask($projectId, $taskId);
            if ($runRec === null) {
                return;
            }
            $this->runs->markTerminalStatus((int) $runRec['id'], $terminalStatus);
            if (! empty($runRec['run_uuid']) && class_exists(DeviceLockService::class)) {
                (new DeviceLockService())->release($runRec['device_ids'], (string) $runRec['run_uuid']);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Re-verify rollout owner account enabled state and device.update permissions (fail closed).
     *
     * @param list<int> $deviceIds
     */
    private function verifyOwnerStillAuthorized(int $effectiveUserId, array $deviceIds): ?string
    {
        if ($effectiveUserId <= 0 || ! class_exists(\App\Models\User::class) || ! class_exists(TaskAuthorizationService::class)) {
            return null;
        }
        try {
            $owner = \App\Models\User::query()->find($effectiveUserId);
            if ($owner === null || (isset($owner->enabled) && ! (bool) $owner->enabled)) {
                return 'rollout owner account is disabled or deleted.';
            }
            $authz = new TaskAuthorizationService($this->runs);
            if (! $authz->isGlobalAdmin($owner) && ! $authz->userAllowsAllDeviceIds($owner, $deviceIds, 'update')) {
                return 'owner lacks update permission on wave devices.';
            }

            return null;
        } catch (\Throwable $e) {
            return 'owner permission re-check unavailable (failing closed): '.$e->getMessage();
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
