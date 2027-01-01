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
use LibreNMS\Plugins\Semaphore\DTO\ExecutionRequest;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\ConfigComplianceService;
use LibreNMS\Plugins\Semaphore\Services\DeviceLockService;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\ExecutionOrchestrator;
use LibreNMS\Plugins\Semaphore\Services\FirmwarePolicyStore;
use LibreNMS\Plugins\Semaphore\Services\MaintenanceService;
use LibreNMS\Plugins\Semaphore\Services\PortAutomationService;
use LibreNMS\Plugins\Semaphore\Services\RolloutStore;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;

/**
 * Handles:
 *   - 4.1 Network Configuration Compliance Dashboard & Audit Ingest
 *   - 4.2 Per-Port Automation with Uplink/Trunk/LACP Protection
 *   - Live ServiceNow Change Approval Verification
 *   - Prometheus Metrics Endpoint (/plugin/semaphore/metrics)
 *   - CSV & Printable HTML/PDF Change Audit Reports (/plugin/semaphore/reports/changes)
 */
final class SemaphoreComplianceController
{
    /** 4.1 Fleet configuration compliance summary & per-rule breakdown. */
    public function report(Request $request, ConfigComplianceService $compliance): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $user = $request->user();
        $authorizedIds = Device::query()->hasAccess($user)->pluck('device_id')->map(static fn ($id): int => (int) $id)->all();
        $authMap = array_fill_keys($authorizedIds, true);
        $rows = array_values(array_filter(
            $compliance->all(),
            static fn (array $r): bool => isset($authMap[(int) ($r['device_id'] ?? 0)])
        ));

        return response()->json([
            'ok' => true,
            'report' => ConfigComplianceService::summarizeFleet($rows, count($authorizedIds)),
            'catalog' => ConfigComplianceService::RULE_CATALOG,
            'rows' => $rows,
        ]);
    }

    /** 4.1 Ingest structured compliance markers from a completed read-only audit Semaphore task. */
    public function ingestAuditTask(
        int $task,
        Request $request,
        TaskService $tasks,
        TaskAuthorizationService $taskAuth,
        RunRecordStore $runs,
        ConfigComplianceService $compliance,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        if ((bool) config('semaphore.read_only_mode', false)) {
            return response()->json(['ok' => false, 'error' => 'Semaphore plugin is in Read-Only Mode.'], 423);
        }
        Gate::authorize('update', Device::class);

        try {
            $rawProj = $request->input('project_id', $request->query('project'));
            $proj = $tasks->resolveProjectId(is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null);
            $data = $tasks->taskWithOutput($task, $proj, 0);
            if (! $taskAuth->canManageTask($request->user(), $data['task'])) {
                return response()->json(['ok' => false, 'error' => 'Not authorized to ingest compliance results for this audit task (requires update on target devices).'], 403);
            }

            $runRec = $runs->findByTask($proj, $task);
            $known = [];
            if ($runRec !== null && $runRec['device_ids'] !== []) {
                foreach (Device::query()->whereIn('device_id', $runRec['device_ids'])->get(['device_id', 'hostname']) as $d) {
                    $known[] = ['device_id' => (int) $d->device_id, 'hostname' => (string) $d->hostname];
                }
            }

            $parsed = ConfigComplianceService::parseAuditOutput((string) ($data['output'] ?? ''), $known);
            $saved = $compliance->upsertResults($parsed, $task);

            return response()->json(['ok' => true, 'ingested' => $saved, 'records' => $parsed]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to ingest compliance audit output.', 502, ['action' => 'compliance.ingest', 'task_id' => $task]);
        }
    }

    /** 4.2 Execute a port-aware Semaphore template on a specific LibreNMS port with infrastructure protection. */
    public function runPortAction(
        Device $device,
        int $port,
        Request $request,
        TaskService $tasks,
        ExecutionOrchestrator $orchestrator,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        if ((bool) config('semaphore.read_only_mode', false)) {
            return response()->json(['ok' => false, 'error' => 'Semaphore plugin is in Read-Only Mode.'], 423);
        }
        Gate::authorize('update', $device);

        try {
            $portRow = DB::table('ports')
                ->where('port_id', $port)
                ->where('device_id', (int) $device->device_id)
                ->first();
            if ($portRow === null) {
                return response()->json(['ok' => false, 'error' => "Port #{$port} not found on {$device->hostname}."], 404);
            }

            $hasNeighbor = Schema::hasTable('links') && DB::table('links')->where('local_port_id', $port)->where('active', 1)->exists();
            $isLacp = Schema::hasTable('ports_stack') && DB::table('ports_stack')
                ->where('device_id', (int) $device->device_id)
                ->where(static function ($q) use ($port): void {
                    $q->where('low_port_id', $port)->orWhere('high_port_id', $port);
                })
                ->where('ifStackStatus', 'active')
                ->exists();

            $portCtx = [
                'ifName' => (string) ($portRow->ifName ?? ''),
                'ifDescr' => (string) ($portRow->ifDescr ?? ''),
                'ifAlias' => (string) ($portRow->ifAlias ?? ''),
                'ifType' => (string) ($portRow->ifType ?? ''),
                'is_trunk' => ! empty($portRow->ifTrunk),
                'is_lacp_member' => $isLacp,
                'has_lldp_neighbor' => $hasNeighbor,
            ];

            $isAdmin = Gate::forUser($request->user())->allows('plugin.admin');
            $forceProtected = $isAdmin && (bool) $request->boolean('force_protected', false);
            $overrideReason = trim((string) $request->input('override_reason', ''));

            $validated = PortAutomationService::validatePortAction(
                (string) $request->input('action', 'diagnostics'),
                $portCtx,
                $request->all(),
                $forceProtected,
                $overrideReason
            );

            $rawProj = $request->input('project_id', $request->query('project'));
            $proj = $tasks->resolveProjectId(is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null);
            $templateId = (int) $request->input('template_id', 0);
            if (! SemaphorePolicy::isTemplateAllowed($templateId)) {
                throw new InvalidArgumentException('Selected port automation template is not allowed.');
            }
            $tpl = null;
            foreach ($tasks->templates($proj) as $t) {
                if ((int) $t['id'] === $templateId) {
                    $tpl = $t;
                    break;
                }
            }
            if ($tpl === null) {
                throw new InvalidArgumentException('Selected port automation template was not found in Semaphore.');
            }

            // Enforce template safety policy, OS/model compatibility, typed confirmation, and maintenance guards (#6).
            $policy = TemplatePolicyService::resolveEffectivePolicy(
                $templateId,
                (string) $tpl['name'],
                app(TemplatePolicyStore::class)->findForTemplate($proj, $templateId)
            );
            $tpl['policy'] = $policy;

            $compat = TemplatePolicyService::checkCompatibility($policy, [[
                'device_id' => (int) $device->device_id,
                'hostname' => (string) $device->hostname,
                'os' => (string) ($device->os ?? ''),
                'hardware' => (string) ($device->hardware ?? ''),
            ]]);
            if (! $compat['compatible']) {
                $reason = $compat['incompatible'][0]['reason'] ?? 'Device is incompatible with this template policy.';

                return response()->json(['ok' => false, 'error' => "Compatibility check failed: {$reason}", 'compatibility' => $compat], 422);
            }

            $dryRun = (bool) $request->boolean('dry_run', false);
            $dryRunBypass = $dryRun && ! empty($policy['safe_dry_run']);
            $requiresConfirm = ! empty($policy['requires_confirm']);
            $confirmText = is_string($request->input('confirm_text')) ? trim($request->input('confirm_text')) : '';

            // Disallow running a non-read_only template disguised under a read-only port action on a protected port.
            if (! $validated['mutating'] && ($policy['risk_level'] ?? 'medium') !== 'read_only' && ! $dryRunBypass) {
                $prot = PortAutomationService::evaluatePortProtection($portCtx);
                if ($prot['protected'] && ! ($forceProtected && $overrideReason !== '')) {
                    throw new InvalidArgumentException(
                        "Cannot run non-read-only template '{$tpl['name']}' (risk: {$policy['risk_level']}) on protected port '{$validated['survey']['interface_name']}'."
                    );
                }
            }

            if ($requiresConfirm && ! $dryRunBypass && strcasecmp($confirmText, (string) $device->hostname) !== 0) {
                return response()->json([
                    'ok' => false,
                    'error' => "Confirmation required: type '{$device->hostname}' to run '{$tpl['name']}'.",
                ], 422);
            }

            $target = SemaphorePolicy::deviceTarget($device);
            if ($target === null) {
                throw new InvalidArgumentException('Device does not have a valid Ansible target.');
            }

            $maintMinutes = $dryRunBypass ? 0 : SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));
            $requireMaint = (bool) config('semaphore.require_maintenance', false) || ! empty($policy['require_maintenance']);
            $maintenance = app(MaintenanceService::class);
            $maintState = $maintenance->deviceMaintenanceState($device);
            $eval = MaintenanceService::evaluateTargets(
                [['device_id' => (int) $device->device_id, 'target' => $target, 'maintenance_state' => $maintState]],
                false,
                $requireMaint,
                $maintMinutes,
                $requiresConfirm || ! empty($policy['require_maintenance']),
                $dryRunBypass
            );
            if ($eval['blockedByUnknown']) {
                return response()->json(['ok' => false, 'error' => "Could not verify LibreNMS maintenance status for '{$device->hostname}'."], 503);
            }
            if ($eval['blockedByRequire']) {
                return response()->json([
                    'ok' => false,
                    'error' => "LibreNMS Scheduled Maintenance required for '{$device->hostname}'. Select a maintenance duration or schedule maintenance first.",
                ], 422);
            }

            $user = $request->user();
            $username = (string) ($user?->username ?: 'user');
            $approvalId = is_numeric($request->input('approval_id')) ? (int) $request->input('approval_id') : null;
            $changeTicket = is_string($request->input('change_ticket')) && trim($request->input('change_ticket')) !== ''
                ? trim($request->input('change_ticket'))
                : null;
            $exec = $orchestrator->execute(new ExecutionRequest(
                projectId: $proj,
                template: $tpl,
                targets: [$target],
                allDeviceIds: [(int) $device->device_id],
                uncoveredIds: $eval['uncoveredIds'],
                maintenanceMinutes: $maintMinutes,
                userId: (int) ($user?->user_id ?? 0),
                username: $username,
                dryRun: $dryRun,
                note: "Port action '{$validated['action']}' on {$validated['survey']['interface_name']}",
                scopeLabel: "{$device->hostname}:{$validated['survey']['interface_name']}",
                survey: $validated['survey'],
                auditDevice: $device,
                changeTicket: $changeTicket,
                approvalId: $approvalId,
                approvalState: 'not_required',
            ));

            if ($exec['errorResponse'] !== null) {
                return $exec['errorResponse'];
            }

            AuditLogger::recordTrigger($username, "{$tpl['name']} ({$validated['action']} {$validated['survey']['interface_name']})", (int) $exec['task']['id'], false, $device);

            return response()->json([
                'ok' => true,
                'task' => $exec['task'],
                'port' => $validated['survey']['interface_name'],
                'action' => $validated['action'],
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Port automation action failed.', 502, ['action' => 'port.run']);
        }
    }

    /** Live ServiceNow Change Ticket approval, window, and CI verification. */
    public function verifyServiceNow(Request $request): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        if ((bool) config('semaphore.read_only_mode', false)) {
            return response()->json(['ok' => false, 'error' => 'Semaphore plugin is in Read-Only Mode.'], 423);
        }
        Gate::authorize('update', Device::class);

        $ticket = trim((string) $request->input('change_ticket', ''));
        $hostnames = is_array($request->input('hostnames'))
            ? array_values(array_map('strval', $request->input('hostnames')))
            : [];

        $result = ChangeApprovalService::verifyServiceNowTicket($ticket, $hostnames);

        return response()->json(['ok' => $result['verified'] || ($result['format_valid'] && ! $result['live_verification_performed'])] + $result);
    }

    /** Prometheus metrics exposition endpoint (/plugin/semaphore/metrics). */
    public function metrics(): Response
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);

        $lines = [
            '# HELP librenms_semaphore_runs_total Total recorded Semaphore automation runs by status',
            '# TYPE librenms_semaphore_runs_total gauge',
        ];

        try {
            if (Schema::hasTable(RunRecordStore::TABLE)) {
                foreach (DB::table(RunRecordStore::TABLE)->selectRaw('status, COUNT(*) AS cnt')->groupBy('status')->get() as $r) {
                    $st = preg_replace('/[^a-z0-9_]/', '_', strtolower((string) $r->status));
                    $lines[] = "librenms_semaphore_runs_total{status=\"{$st}\"} ".(int) $r->cnt;
                }
            }
        } catch (\Throwable) {
        }

        $lines[] = '# HELP librenms_semaphore_rollouts_total Rolling deployments by status';
        $lines[] = '# TYPE librenms_semaphore_rollouts_total gauge';
        try {
            if (Schema::hasTable(RolloutStore::TABLE)) {
                foreach (DB::table(RolloutStore::TABLE)->selectRaw('status, COUNT(*) AS cnt')->groupBy('status')->get() as $r) {
                    $st = preg_replace('/[^a-z0-9_]/', '_', strtolower((string) $r->status));
                    $lines[] = "librenms_semaphore_rollouts_total{status=\"{$st}\"} ".(int) $r->cnt;
                }
            }
        } catch (\Throwable) {
        }

        $lines[] = '# HELP librenms_semaphore_device_locks_active Currently active DB-backed device execution locks';
        $lines[] = '# TYPE librenms_semaphore_device_locks_active gauge';
        try {
            $activeLocks = Schema::hasTable(DeviceLockService::TABLE)
                ? DB::table(DeviceLockService::TABLE)->where('expires_at', '>', time())->count()
                : 0;
            $lines[] = "librenms_semaphore_device_locks_active {$activeLocks}";
        } catch (\Throwable) {
        }

        $lines[] = '# HELP librenms_semaphore_firmware_policies_total Configured offline firmware compliance policies';
        $lines[] = '# TYPE librenms_semaphore_firmware_policies_total gauge';
        try {
            $fwCount = Schema::hasTable(FirmwarePolicyStore::TABLE) ? DB::table(FirmwarePolicyStore::TABLE)->count() : 0;
            $lines[] = "librenms_semaphore_firmware_policies_total {$fwCount}";
        } catch (\Throwable) {
        }

        return response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Export change audit report as CSV, print-ready HTML (for Save as PDF), or JSON. */
    public function changeReport(Request $request, TaskAuthorizationService $taskAuth): Response|JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $format = strtolower(trim((string) $request->query('format', 'csv')));
        $limit = max(1, min(1000, (int) $request->query('limit', 200)));
        $user = $request->user();
        $rows = [];
        try {
            if (Schema::hasTable(RunRecordStore::TABLE)) {
                $rawRows = DB::table(RunRecordStore::TABLE)->orderByDesc('id')->limit($limit)->get();
                $allDevIds = [];
                $decodedByIdx = [];
                foreach ($rawRows as $idx => $r) {
                    $devIds = is_string($r->device_ids ?? null) ? (json_decode($r->device_ids, true) ?: []) : [];
                    $cleanIds = is_array($devIds) ? array_values(array_map('intval', $devIds)) : [];
                    $decodedByIdx[$idx] = $cleanIds;
                    foreach ($cleanIds as $id) {
                        $allDevIds[$id] = $id;
                    }
                }
                $visibleMap = $user !== null ? $taskAuth->visibleDeviceIdMap($user, array_values($allDevIds)) : [];

                foreach ($rawRows as $idx => $r) {
                    $cleanIds = $decodedByIdx[$idx];
                    $ownerId = (int) ($r->user_id ?? 0);
                    if ($user === null || ! TaskAuthorizationService::canViewFromVisibleMap($user, $visibleMap, $cleanIds, $ownerId)) {
                        continue;
                    }
                    $rows[] = [
                        'run_uuid' => (string) ($r->run_uuid ?? ''),
                        'created_at' => (string) ($r->created_at ?? ''),
                        'username' => (string) ($r->username ?? ''),
                        'project_id' => (int) ($r->project_id ?? 0),
                        'template_id' => (int) ($r->template_id ?? 0),
                        'task_id' => (int) ($r->task_id ?? 0),
                        'change_ticket' => (string) ($r->change_ticket ?? ''),
                        'approval_state' => (string) ($r->approval_state ?? ''),
                        'status' => (string) ($r->status ?? ''),
                        'validation_state' => (string) ($r->validation_state ?? ''),
                        'device_count' => count($cleanIds),
                        'git_ref' => (string) ($r->git_ref ?? ''),
                    ];
                }
            }
        } catch (\Throwable) {
        }

        if ($format === 'json') {
            return response()->json(['ok' => true, 'count' => count($rows), 'runs' => $rows]);
        }

        if ($format === 'html') {
            return response(self::renderPrintableReportHtml($rows), 200, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        return response(self::renderChangeReportCsv($rows), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="semaphore-change-report.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param list<array<string,mixed>> $rows */
    public static function renderChangeReportCsv(array $rows): string
    {
        $headers = ['run_uuid', 'created_at', 'username', 'project_id', 'template_id', 'task_id', 'change_ticket', 'approval_state', 'status', 'validation_state', 'device_count', 'git_ref'];
        $out = [implode(',', $headers)];
        foreach ($rows as $r) {
            $cols = [];
            foreach ($headers as $h) {
                $val = (string) ($r[$h] ?? '');
                // Guard against CSV spreadsheet formula injection
                if ($val !== '' && in_array($val[0], ['=', '+', '-', '@'], true)) {
                    $val = "'".$val;
                }
                $cols[] = '"'.str_replace('"', '""', $val).'"';
            }
            $out[] = implode(',', $cols);
        }

        return implode("\n", $out)."\n";
    }

    /** @param list<array<string,mixed>> $rows */
    public static function renderPrintableReportHtml(array $rows): string
    {
        $trs = '';
        foreach ($rows as $r) {
            $trs .= '<tr>';
            foreach (['created_at', 'username', 'task_id', 'change_ticket', 'approval_state', 'status', 'validation_state', 'device_count', 'git_ref'] as $col) {
                $trs .= '<td>'.htmlspecialchars((string) ($r[$col] ?? ''), ENT_QUOTES, 'UTF-8').'</td>';
            }
            $trs .= '</tr>';
        }
        $generated = htmlspecialchars(gmdate('Y-m-d H:i:s').' UTC', ENT_QUOTES, 'UTF-8');

        return "<!DOCTYPE html><html><head><meta charset=\"utf-8\"><title>LibreNMS Semaphore Change Audit Report</title>"
            .'<style>body{font-family:system-ui,sans-serif;margin:24px;color:#111}table{border-collapse:collapse;width:100%;font-size:12px}th,td{border:1px solid #ccc;padding:6px 8px;text-align:left}th{background:#f3f4f6}@media print{.no-print{display:none}}</style>'
            ."</head><body><div class=\"no-print\" style=\"margin-bottom:12px\"><button onclick=\"window.print()\">Print / Save as PDF</button></div>"
            ."<h2>LibreNMS Semaphore Change Audit Report</h2><p>Generated: {$generated} · Records: ".count($rows).'</p>'
            .'<table><thead><tr><th>Timestamp</th><th>Engineer</th><th>Task</th><th>Change Ticket</th><th>Approval</th><th>Status</th><th>Validation</th><th>Devices</th><th>Git Ref</th></tr></thead>'
            ."<tbody>{$trs}</tbody></table></body></html>";
    }
}
