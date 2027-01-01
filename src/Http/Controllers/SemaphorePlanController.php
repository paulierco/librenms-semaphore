<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
use LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\FailureClassifierService;
use LibreNMS\Plugins\Semaphore\Services\FirmwareCampaignService;
use LibreNMS\Plugins\Semaphore\Services\FirmwarePolicyStore;
use LibreNMS\Plugins\Semaphore\Services\ImmutablePlanService;
use LibreNMS\Plugins\Semaphore\Services\NacCampaignService;
use LibreNMS\Plugins\Semaphore\Services\OxidizedService;
use LibreNMS\Plugins\Semaphore\Services\RolloutStore;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\StructuredResultService;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;

/**
 * Handles:
 *   - 2.2 #6 Immutable Execution Plans (freeze, list, verify drift before execution)
 *   - 2.2 #7 Firmware Campaign Management Dashboard (per-platform fleet progress)
 */
final class SemaphorePlanController
{
    public function index(Request $request, ImmutablePlanService $plans, TaskAuthorizationService $taskAuth): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $rawProj = $request->query('project');
        $proj = is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null;
        $user = $request->user();
        $recent = $plans->recent($proj, 25);
        $allDevIds = [];
        foreach ($recent as $p) {
            foreach (is_array($p['device_ids'] ?? null) ? $p['device_ids'] : [] as $id) {
                $allDevIds[(int) $id] = (int) $id;
            }
        }
        $visibleMap = $user !== null ? $taskAuth->visibleDeviceIdMap($user, array_values($allDevIds)) : [];
        $visible = array_values(array_filter(
            $recent,
            static function (array $p) use ($visibleMap, $user): bool {
                $ids = is_array($p['device_ids'] ?? null) ? $p['device_ids'] : [];
                $owner = (int) ($p['user_id'] ?? 0);

                return $user !== null && TaskAuthorizationService::canViewFromVisibleMap($user, $visibleMap, $ids, $owner);
            }
        ));

        return response()->json(['ok' => true, 'plans' => $visible]);
    }

    public function store(Request $request, TaskService $tasks, ImmutablePlanService $plans): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        try {
            $rawProj = $request->input('project_id', $request->query('project'));
            $proj = $tasks->resolveProjectId(is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null);
            $templateId = (int) $request->input('template_id', 0);
            if ($templateId <= 0) {
                throw new InvalidArgumentException('template_id is required.');
            }
            $username = (string) ($request->user()?->username ?: 'user');
            $frozen = $plans->freeze($proj, $templateId, $username, $request->all());
            AuditLogger::recordResourceChange($username, 'froze immutable execution plan', 'execution_plan', (int) ($frozen['id'] ?? 0));

            return response()->json(['ok' => true, 'plan' => $frozen], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to freeze execution plan.', 500, ['action' => 'plan.store']);
        }
    }

    public function verify(int $plan, Request $request, ImmutablePlanService $plans): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('update', Device::class);

        $frozen = $plans->find($plan);
        if ($frozen === null) {
            return response()->json(['ok' => false, 'error' => "Immutable execution plan #{$plan} not found."], 404);
        }

        try {
            $check = ImmutablePlanService::verifyIntegrity($frozen, $request->all());

            return response()->json(['ok' => $check['valid'], 'plan_uuid' => $frozen['plan_uuid'], 'version' => $frozen['version']] + $check, $check['valid'] ? 200 : 409);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function campaigns(Request $request, FirmwarePolicyStore $policyStore, RolloutStore $rolloutStore): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $user = $request->user();
        $devices = [];
        foreach (Device::query()
            ->hasAccess($user)
            ->with(['location' => static fn ($q) => $q->select(['id', 'location'])])
            ->get(['device_id', 'hostname', 'os', 'hardware', 'version', 'location_id']) as $d) {
            $devices[] = [
                'device_id' => (int) $d->device_id,
                'hostname' => (string) $d->hostname,
                'os' => (string) ($d->os ?? ''),
                'hardware' => (string) ($d->hardware ?? ''),
                'version' => (string) ($d->version ?? ''),
                'location' => trim((string) ($d->location->location ?? '')),
            ];
        }

        $campaigns = FirmwareCampaignService::buildCampaigns(
            $devices,
            $policyStore->all(),
            $rolloutStore->recentForProject(null, 50)
        );

        return response()->json(['ok' => true, 'campaigns' => $campaigns]);
    }

    /** 2.2 #8 NAC rollout campaign port classification across authorized LibreNMS devices. */
    public function nacCampaign(Request $request): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $user = $request->user();
        $devIds = Device::query()->hasAccess($user)->pluck('device_id')->map(static fn ($id): int => (int) $id)->all();
        $ports = [];
        try {
            if ($devIds !== [] && Schema::hasTable('ports')) {
                $neighborPortIds = Schema::hasTable('links')
                    ? array_fill_keys(DB::table('links')->whereIn('local_device_id', $devIds)->where('active', 1)->pluck('local_port_id')->map(static fn ($id): int => (int) $id)->all(), true)
                    : [];
                $lacpPortIds = Schema::hasTable('ports_stack')
                    ? array_fill_keys(DB::table('ports_stack')->whereIn('device_id', $devIds)->where('ifStackStatus', 'active')->pluck('low_port_id')->map(static fn ($id): int => (int) $id)->all(), true)
                    : [];
                foreach (DB::table('ports')->whereIn('device_id', $devIds)->where('deleted', 0)->where('disabled', 0)->limit(15000)->get(['port_id', 'device_id', 'ifName', 'ifDescr', 'ifAlias', 'ifType', 'ifVlan', 'ifTrunk']) as $p) {
                    $pid = (int) $p->port_id;
                    $ports[] = [
                        'port_id' => $pid,
                        'device_id' => (int) $p->device_id,
                        'ifName' => (string) ($p->ifName ?? ''),
                        'ifDescr' => (string) ($p->ifDescr ?? ''),
                        'ifAlias' => (string) ($p->ifAlias ?? ''),
                        'ifType' => (string) ($p->ifType ?? ''),
                        'vlan_id' => is_numeric($p->ifVlan ?? null) ? (int) $p->ifVlan : 0,
                        'is_trunk' => ! empty($p->ifTrunk),
                        'is_lacp_member' => isset($lacpPortIds[$pid]),
                        'has_lldp_neighbor' => isset($neighborPortIds[$pid]),
                    ];
                }
            }
        } catch (\Throwable) {
        }

        $rawExcl = trim((string) $request->query('excluded_vlans', ''));
        $excludedVlans = $rawExcl !== '' ? array_values(array_filter(array_map('intval', explode(',', $rawExcl)))) : [];

        return response()->json([
            'ok' => true,
            'nac' => NacCampaignService::classifyPorts($ports, ['excluded_vlans' => $excludedVlans]),
        ]);
    }

    /** 2.2 #10 Standardized printable Change Evidence Report (HTML / Save as PDF) with #11 Failure Classification. */
    public function evidenceReport(
        int $task,
        Request $request,
        TaskService $tasks,
        TaskAuthorizationService $taskAuth,
        RunRecordStore $runs,
    ): Response|JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $rawProj = $request->query('project');
            $proj = $tasks->resolveProjectId(is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null);
            $data = $tasks->taskWithOutput($task, $proj, 0);
            if (! $taskAuth->canViewTask($request->user(), $data['task'])) {
                return response()->json(['ok' => false, 'error' => 'Not authorized to view evidence report for this task.'], 403);
            }
            $runRec = $runs->findByTask($proj, $task) ?? [
                'run_uuid' => null,
                'task_id' => $task,
                'username' => '',
                'status' => (string) ($data['task']['status'] ?? ''),
                'validation_state' => 'not_run',
                'created_at' => (string) ($data['task']['created'] ?? ''),
            ];
            $structured = is_array($runRec['device_results'] ?? null)
                ? $runRec['device_results']
                : StructuredResultService::buildFromTaskOutput((string) ($data['output'] ?? ''));

            $oxDiff = '';
            $revs = is_array($runRec['oxidized_revisions'] ?? null) ? $runRec['oxidized_revisions'] : [];
            $ox = new OxidizedService();
            if ($ox->isEnabled() && $revs !== []) {
                $firstHost = (string) array_key_first($revs);
                $from = (string) ($revs[$firstHost]['before'] ?? '');
                $to = (string) ($revs[$firstHost]['after'] ?? '');
                if ($from !== '' && $to !== '' && $from !== $to) {
                    $dev = Device::query()->where('hostname', $firstHost)->first();
                    if ($dev === null || Gate::allows('configBackupView', $dev)) {
                        $rawDiff = (string) ($ox->getDiff($firstHost, $from, $to) ?? '');
                        $oxDiff = SemaphorePolicy::redactSensitiveOutput($rawDiff);
                    }
                }
            }

            return response(self::renderChangeEvidenceHtml($runRec, $structured, $oxDiff), 200, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to generate change evidence report.', 502, ['action' => 'plan.evidence_report', 'task_id' => $task]);
        }
    }

    /**
     * Render standardized Change Evidence HTML/PDF report (2.2 #10 & #11).
     *
     * @param array<string,mixed> $runRec
     * @param array<string,mixed> $structured
     */
    public static function renderChangeEvidenceHtml(array $runRec, array $structured, string $configDiff = ''): string
    {
        $e = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $outcome = DeviceStateSnapshotService::classifyOutcome(
            (string) ($runRec['status'] ?? ''),
            is_array($runRec['validation_result'] ?? null) ? $runRec['validation_result'] : null
        );

        $devices = is_array($structured['devices'] ?? null) ? $structured['devices'] : [];
        $failedItems = [];
        $devRows = '';
        foreach ($devices as $d) {
            $st = (string) ($d['status'] ?? 'unknown');
            $cls = '';
            if (in_array($st, ['failed', 'unreachable', 'error'], true)) {
                $c = FailureClassifierService::classify((string) ($d['error'] ?? $st), $st);
                $cls = $c['label'];
                $failedItems[] = ['hostname' => (string) ($d['hostname'] ?? ''), 'status' => $st, 'message' => (string) ($d['error'] ?? $st)];
            }
            $devRows .= '<tr>'
                .'<td>'.$e($d['hostname'] ?? '').'</td>'
                .'<td>'.$e($st).'</td>'
                .'<td>'.$e($d['previous_version'] ?? '—').'</td>'
                .'<td>'.$e($d['current_version'] ?? '—').'</td>'
                .'<td>'.$e($cls ?: '—').'</td>'
                .'</tr>';
        }

        $failureSummary = FailureClassifierService::summarize($failedItems);
        $failHtml = $failureSummary === []
            ? '<p>No failures recorded.</p>'
            : '<ul>'.implode('', array_map(static fn (array $g): string => '<li><strong>'.$e($g['label']).'</strong>: '.$e($g['count']).'</li>', $failureSummary)).'</ul>';

        $diffBlock = trim($configDiff) !== ''
            ? '<pre style="background:#f8fafc;border:1px solid #cbd5e1;padding:10px;font-size:11px;overflow:auto">'.$e($configDiff).'</pre>'
            : '<p>No Oxidized configuration differences captured.</p>';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Change Evidence Report</title>'
            .'<style>body{font-family:system-ui,sans-serif;margin:24px;color:#111;max-width:960px}h1,h2{border-bottom:1px solid #e2e8f0;padding-bottom:4px}table{border-collapse:collapse;width:100%;font-size:12px;margin:10px 0}th,td{border:1px solid #cbd5e1;padding:6px 8px;text-align:left}th{background:#f1f5f9}@media print{.no-print{display:none}}</style>'
            .'</head><body>'
            .'<div class="no-print" style="margin-bottom:12px"><button onclick="window.print()">Print / Save as PDF</button></div>'
            .'<h1>LibreNMS Semaphore — Change Evidence Report</h1>'
            .'<h2>1. Change Reference &amp; Authorization</h2>'
            .'<table><tr><th>Change Ticket</th><td>'.$e($runRec['change_ticket'] ?? 'N/A').'</td><th>Run UUID</th><td>'.$e($runRec['run_uuid'] ?? 'N/A').'</td></tr>'
            .'<tr><th>Engineer</th><td>'.$e($runRec['username'] ?? 'N/A').'</td><th>Approval State</th><td>'.$e($runRec['approval_state'] ?? 'not_required').'</td></tr>'
            .'<tr><th>Semaphore Task</th><td>#'.$e($runRec['task_id'] ?? 0).'</td><th>Git Ref</th><td>'.$e($runRec['git_ref'] ?? 'Template default').'</td></tr></table>'
            .'<h2>2. Operational Validation &amp; Timeline</h2>'
            .'<table><tr><th>Execution Status</th><td>'.$e($runRec['status'] ?? 'unknown').'</td><th>Network Outcome</th><td><strong>'.$e($outcome).'</strong></td></tr>'
            .'<tr><th>Started</th><td>'.$e($runRec['created_at'] ?? '—').'</td><th>Report Generated</th><td>'.$e(gmdate('c')).'</td></tr></table>'
            .'<h2>3. Target Outcomes (Before &amp; After State)</h2>'
            .'<table><thead><tr><th>Device</th><th>Status</th><th>Before Version</th><th>After Version</th><th>Failure Classification</th></tr></thead><tbody>'.($devRows ?: '<tr><td colspan="5">No per-device records</td></tr>').'</tbody></table>'
            .'<h2>4. Failure Classification Summary</h2>'.$failHtml
            .'<h2>5. Configuration Differences (Oxidized)</h2>'.$diffBlock
            .'<h2>6. Exceptions &amp; Recovery Actions</h2>'
            .'<p>Maintenance Schedule ID: '.$e($runRec['maintenance_schedule_id'] ?? 'None').' · Validation State: '.$e($runRec['validation_state'] ?? 'not_run').'</p>'
            .'</body></html>';
    }
}
