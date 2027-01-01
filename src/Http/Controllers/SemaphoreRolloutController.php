<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\OxidizedService;
use LibreNMS\Plugins\Semaphore\Services\RolloutService;
use LibreNMS\Plugins\Semaphore\Services\RolloutStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;
use LibreNMS\Plugins\Semaphore\Services\TopologyPlannerService;

final class SemaphoreRolloutController
{
    public function index(Request $request, RolloutStore $store, TaskAuthorizationService $taskAuth): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $rawProj = $request->query('project');
        $proj = is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null;
        $user = $request->user();
        $recent = $store->recentForProject($proj, 25);
        $allDevIds = [];
        $waveIdsByRollout = [];
        foreach ($recent as $idx => $r) {
            $ids = [];
            foreach (is_array($r['waves'] ?? null) ? $r['waves'] : [] as $w) {
                if (is_array($w['device_ids'] ?? null)) {
                    foreach ($w['device_ids'] as $id) {
                        $iid = (int) $id;
                        $ids[] = $iid;
                        $allDevIds[$iid] = $iid;
                    }
                }
            }
            $waveIdsByRollout[$idx] = $ids;
        }
        $visibleMap = $user !== null ? $taskAuth->visibleDeviceIdMap($user, array_values($allDevIds)) : [];
        $visible = [];
        foreach ($recent as $idx => $r) {
            $owner = (int) ($r['user_id'] ?? 0);
            if ($user !== null && TaskAuthorizationService::canViewFromVisibleMap($user, $visibleMap, $waveIdsByRollout[$idx], $owner)) {
                $visible[] = $r;
            }
        }

        return response()->json(['ok' => true, 'rollouts' => $visible]);
    }

    public function preview(Request $request, TopologyPlannerService $topology): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $devices = $this->resolveAuthorizedDevices($request);
            $ids = array_map(static fn (array $d): int => $d['device_id'], $devices);
            $edges = $topology->loadTopologyEdges($ids);
            $plan = TopologyPlannerService::buildPlan($devices, $edges, [
                'canary_size' => (int) $request->input('canary_size', 2),
                'wave_sizes' => RolloutService::parseWaveSizes($request->input('wave_sizes', '10,40,150')),
                'max_per_site' => (int) $request->input('max_per_site', 0),
                'leaf_first' => (bool) $request->boolean('leaf_first', true),
                'protect_redundant_pairs' => (bool) $request->boolean('protect_redundant_pairs', true),
            ]);

            // 2.2 #5 Deployment Simulation & Impact Preview (batched endpoint count + Oxidized backup freshness)
            $endpointsByDev = [];
            try {
                if (Schema::hasTable('ports_fdb')) {
                    foreach (DB::table('ports_fdb')->selectRaw('device_id, COUNT(DISTINCT mac_address) AS cnt')->whereIn('device_id', $ids)->groupBy('device_id')->get() as $r) {
                        $endpointsByDev[(int) $r->device_id] = (int) $r->cnt;
                    }
                } elseif (Schema::hasTable('ports')) {
                    foreach (DB::table('ports')->selectRaw('device_id, COUNT(*) AS cnt')->whereIn('device_id', $ids)->where('ifOperStatus', 'up')->where('deleted', 0)->groupBy('device_id')->get() as $r) {
                        $endpointsByDev[(int) $r->device_id] = (int) $r->cnt;
                    }
                }
            } catch (\Throwable) {
            }

            $missingBakIds = [];
            try {
                $ox = new OxidizedService();
                if ($ox->isEnabled() && count($devices) <= 25) {
                    $maxAge = max(1, (int) config('semaphore.oxidized_max_age_hours', 24));
                    foreach ($devices as $d) {
                        $fresh = $ox->checkBackupFreshness((string) $d['hostname'], $maxAge);
                        if (! $fresh['fresh']) {
                            $missingBakIds[] = (int) $d['device_id'];
                        }
                    }
                }
            } catch (\Throwable) {
            }

            $impact = TopologyPlannerService::buildImpactSummary($plan, [
                'soak_minutes' => max(0, min(120, (int) $request->input('soak_minutes', 0))),
                'endpoints_by_device' => $endpointsByDev,
                'missing_backup_device_ids' => $missingBakIds,
            ]);

            $previewProj = (int) $request->input('project_id', $request->query('project') ?? '0');
            $previewTpl = (int) $request->input('template_id', 0);
            $previewRb = ! empty($request->input('rollback_template_id')) ? (int) $request->input('rollback_template_id') : null;
            $planHash = $previewProj > 0 && $previewTpl > 0
                ? RolloutService::computePlanHash($previewProj, $previewTpl, $previewRb, $plan['waves'], [
                    'dry_run' => $request->boolean('dry_run', false),
                    'maintenance_minutes' => SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0)),
                    'soak_minutes' => max(0, min(120, (int) $request->input('soak_minutes', 0))),
                    'max_failures' => max(0, min(100, (int) $request->input('max_failures', 0))),
                ])
                : null;

            return response()->json(['ok' => true, 'totalDevices' => count($devices), 'impact' => $impact, 'plan_hash' => $planHash] + $plan);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to build topology wave plan.', 502, ['action' => 'rollout.preview']);
        }
    }

    public function store(Request $request, TaskService $tasks, RolloutService $rollouts, TemplatePolicyStore $policyStore): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $rawProj = $request->input('project_id', $request->query('project'));
            $proj = $tasks->resolveProjectId(is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null);
            $templateId = (int) $request->input('template_id', 0);
            if (! SemaphorePolicy::isTemplateAllowed($templateId)) {
                throw new InvalidArgumentException('Selected template is not allowed.');
            }
            $tpl = null;
            foreach ($tasks->templates($proj) as $t) {
                if ((int) $t['id'] === $templateId) {
                    $tpl = $t;
                    break;
                }
            }
            if ($tpl === null) {
                throw new InvalidArgumentException('Selected template was not found in Semaphore.');
            }

            $devices = $this->resolveAuthorizedDevices($request);
            $policy = TemplatePolicyService::resolveEffectivePolicy($templateId, (string) $tpl['name'], $policyStore->findForTemplate($proj, $templateId));
            $compat = TemplatePolicyService::checkCompatibility($policy, $devices);
            if ($compat['incompatible'] !== []) {
                $msg = 'Incompatible target device(s): '.implode('; ', array_map(
                    static fn (array $r): string => "{$r['hostname']} ({$r['reason']})",
                    array_slice($compat['incompatible'], 0, 5)
                ));

                return response()->json(['ok' => false, 'error' => $msg, 'compatibility' => $compat], 422);
            }

            $user = $request->user();
            $username = (string) ($user?->username ?: 'user');
            $userId = (int) ($user?->user_id ?? 0);

            $rawApproval = $request->input('approval_id');
            $approvalId = is_scalar($rawApproval) && ctype_digit((string) $rawApproval) && (int) $rawApproval > 0
                ? (int) $rawApproval
                : null;
            $rawTicket = $request->input('change_ticket');
            $changeTicket = is_string($rawTicket) && trim($rawTicket) !== '' ? trim($rawTicket) : null;
            $rawConfirm = $request->input('confirm_text');
            $confirmText = is_string($rawConfirm) && trim($rawConfirm) !== '' ? trim($rawConfirm) : null;

            // Explicit allow-list only (never pass $request->all() into RolloutService).
            // Never accept confirmed_by, confirmed_at, confirm_expected, or rollback_template_meta from client input.
            $rawRollbackTpl = $request->input('rollback_template_id');
            $rollbackTplId = is_scalar($rawRollbackTpl) && ctype_digit((string) $rawRollbackTpl) && (int) $rawRollbackTpl > 0
                ? (int) $rawRollbackTpl
                : null;
            $options = [
                'canary_size' => (int) $request->input('canary_size', 2),
                'wave_sizes' => $request->input('wave_sizes', '10,40,150'),
                'max_per_site' => (int) $request->input('max_per_site', 0),
                'leaf_first' => (bool) $request->boolean('leaf_first', true),
                'protect_redundant_pairs' => (bool) $request->boolean('protect_redundant_pairs', true),
                'soak_minutes' => (int) $request->input('soak_minutes', 0),
                'max_failures' => (int) $request->input('max_failures', 0),
                'manual_approval' => (bool) $request->boolean('manual_approval', false),
                'maintenance_minutes' => $request->input('maintenance_minutes', 0),
                'dry_run' => (bool) $request->boolean('dry_run', false),
                'rollback_template_id' => $rollbackTplId,
                'approval_id' => $approvalId,
                'change_ticket' => $changeTicket,
                'confirm_text' => $confirmText,
                'template_survey_vars' => is_array($tpl['surveyVars'] ?? null) ? $tpl['surveyVars'] : [],
                'survey' => is_array($request->input('survey')) ? $request->input('survey') : [],
                'rollback_survey' => is_array($request->input('rollback_survey')) ? $request->input('rollback_survey') : [],
            ];

            $rollout = $rollouts->create(
                $proj,
                $templateId,
                (string) $tpl['name'],
                (string) $request->input('name', "{$tpl['name']} rollout"),
                $userId,
                $username,
                $devices,
                $options
            );
            AuditLogger::recordResourceChange($username, 'created rolling deployment', 'rollout', (int) $rollout['id']);

            return response()->json(['ok' => true, 'rollout' => $rollout], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to create rolling deployment.', 502, ['action' => 'rollout.store']);
        }
    }

    public function advance(int $rollout, Request $request, RolloutService $rollouts): JsonResponse
    {
        return $this->runAction($rollout, $request, fn (string $u): array => $rollouts->advance($rollout, $u), 'rollout.advance');
    }

    public function approve(int $rollout, Request $request, RolloutService $rollouts): JsonResponse
    {
        return $this->runAction(
            $rollout,
            $request,
            fn (string $u, int $uid, bool $isAdmin): array => $rollouts->approveNextWave($rollout, $u, $uid, $isAdmin),
            'rollout.approve'
        );
    }

    public function pause(int $rollout, Request $request, RolloutService $rollouts): JsonResponse
    {
        return $this->runAction($rollout, $request, fn (string $u): array => $rollouts->pause($rollout, "Paused by {$u}"), 'rollout.pause');
    }

    public function resume(int $rollout, Request $request, RolloutService $rollouts): JsonResponse
    {
        return $this->runAction($rollout, $request, fn (string $u): array => $rollouts->resume($rollout, $u), 'rollout.resume');
    }

    public function retry(int $rollout, Request $request, RolloutService $rollouts): JsonResponse
    {
        return $this->runAction($rollout, $request, fn (string $u): array => $rollouts->retryFailedWave($rollout, $u), 'rollout.retry');
    }

    public function skip(int $rollout, Request $request, RolloutService $rollouts): JsonResponse
    {
        return $this->runAction($rollout, $request, fn (string $u): array => $rollouts->skipFailedWave($rollout, $u), 'rollout.skip');
    }

    public function abort(int $rollout, Request $request, RolloutService $rollouts): JsonResponse
    {
        return $this->runAction($rollout, $request, fn (string $u): array => $rollouts->abort($rollout, $u), 'rollout.abort');
    }

    public function rollback(int $rollout, Request $request, RolloutService $rollouts): JsonResponse
    {
        return $this->runAction($rollout, $request, fn (string $u): array => $rollouts->triggerRollback($rollout, $u), 'rollout.rollback');
    }

    /** @param callable(string,int,bool):array<string,mixed> $fn */
    private function runAction(int $rolloutId, Request $request, callable $fn, string $action): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        // During emergency Read-Only Mode, allow only pause & abort safety actions (#8).
        if ((bool) config('semaphore.read_only_mode', false) && ! in_array($action, ['rollout.pause', 'rollout.abort'], true)) {
            return response()->json([
                'ok' => false,
                'error' => 'Semaphore plugin is in emergency Read-Only Mode. Only Pause and Abort are permitted.',
            ], 423);
        }

        $user = $request->user();
        $isAdmin = Gate::forUser($user)->allows('plugin.admin');
        $store = app(RolloutStore::class);
        $record = $store->find($rolloutId);
        if ($record === null) {
            return response()->json(['ok' => false, 'error' => "Rolling deployment #{$rolloutId} not found."], 404);
        }

        // Per-device authorization (prevent IDOR across limited-scope engineers — #7).
        if (! $isAdmin) {
            $allIds = [];
            foreach ((array) ($record['waves'] ?? []) as $w) {
                foreach ((array) ($w['device_ids'] ?? []) as $did) {
                    if ((int) $did > 0) {
                        $allIds[(int) $did] = (int) $did;
                    }
                }
            }
            if ($allIds !== [] && ! app(TaskAuthorizationService::class)->userAllowsAllDeviceIds($user, array_values($allIds), 'update')) {
                return response()->json([
                    'ok' => false,
                    'error' => 'You are not authorized to control this rolling deployment because it targets devices outside your update scope.',
                ], 403);
            }
        }

        try {
            $username = (string) ($user?->username ?: 'user');
            $userId = (int) ($user?->user_id ?? 0);
            $res = $fn($username, $userId, $isAdmin);

            return response()->json(['ok' => true, 'rollout' => $res]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Rolling deployment action failed.', 502, ['action' => $action]);
        }
    }

    /** @return list<array{device_id:int,hostname:string,target:string,location_id:int,location:string,os:string,hardware:string}> */
    private function resolveAuthorizedDevices(Request $request): array
    {
        $user = $request->user();
        $groupId = (int) $request->input('group_id', 0);
        $models = [];

        if ($groupId > 0) {
            $group = DeviceGroup::findOrFail($groupId);
            abort_unless(DeviceGroup::query()->hasAccess($user)->where('id', $group->id)->exists(), 403);
            $models = $group->devices()
                ->with(['location' => static fn ($q) => $q->select(['id', 'location'])])
                ->get(['devices.device_id', 'hostname', 'ip', 'os', 'hardware', 'location_id']);
        } else {
            $ids = SemaphorePolicy::parseSelectedDeviceIds($request->input('selected_device_ids'), true) ?? [];
            $models = Device::query()
                ->hasAccess($user)
                ->with(['location' => static fn ($q) => $q->select(['id', 'location'])])
                ->whereIn('device_id', $ids)
                ->get(['device_id', 'hostname', 'ip', 'os', 'hardware', 'location_id']);
        }

        $out = [];
        foreach ($models as $dev) {
            if (! Gate::forUser($user)->allows('update', $dev)) {
                continue;
            }
            $target = SemaphorePolicy::deviceTarget($dev);
            if ($target === null) {
                continue;
            }
            $out[] = [
                'device_id' => (int) $dev->device_id,
                'hostname' => (string) $dev->hostname,
                'target' => $target,
                'location_id' => (int) ($dev->location_id ?? 0),
                'location' => trim((string) ($dev->location->location ?? '')),
                'os' => (string) ($dev->os ?? ''),
                'hardware' => (string) ($dev->hardware ?? ''),
            ];
        }
        if ($out === []) {
            throw new InvalidArgumentException('No authorized target devices found for rolling deployment.');
        }

        return $out;
    }
}
