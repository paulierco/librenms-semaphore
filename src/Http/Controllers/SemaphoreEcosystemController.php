<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\PluginEcosystemService;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\StructuredResultService;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;

final class SemaphoreEcosystemController
{
    /** Return contextual sibling-plugin links (Graylog, Akvorado, Nautobot, WebSSH, MTR, AI) + optional Nautobot context. */
    public function deviceContext(Device $device, PluginEcosystemService $ecosystem): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('view', $device);

        $devInfo = [
            'device_id' => (int) $device->device_id,
            'hostname' => (string) $device->hostname,
            'ip' => SemaphorePolicy::deviceIp($device),
        ];

        return response()->json([
            'ok' => true,
            'device' => $devInfo,
            'links' => PluginEcosystemService::buildDeviceLinks($devInfo),
            'nautobot' => $ecosystem->fetchNautobotContext((string) $device->hostname),
        ]);
    }

    /** Assemble a unified Section 5 Incident Evidence Bundle for a Semaphore task. */
    public function taskEvidence(
        int $task,
        Request $request,
        TaskService $tasks,
        TaskAuthorizationService $taskAuth,
        RunRecordStore $runs,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        try {
            $rawProj = $request->query('project');
            $proj = $tasks->resolveProjectId(is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null);
            $data = $tasks->taskWithOutput($task, $proj, 0);
            if (! $taskAuth->canViewTask($request->user(), $data['task'])) {
                return response()->json(['ok' => false, 'error' => 'You are not authorized to view evidence for this task.'], 403);
            }

            $runRec = $runs->findByTask($proj, $task);
            if ($runRec === null) {
                return response()->json(['ok' => false, 'error' => 'No persistent run record found for this task.'], 404);
            }

            $devices = [];
            if ($runRec['device_ids'] !== []) {
                foreach (Device::query()->whereIn('device_id', $runRec['device_ids'])->get(['device_id', 'hostname', 'ip']) as $d) {
                    $devices[] = [
                        'device_id' => (int) $d->device_id,
                        'hostname' => (string) $d->hostname,
                        'ip' => SemaphorePolicy::deviceIp($d),
                        'target' => SemaphorePolicy::deviceTarget($d) ?? (string) $d->hostname,
                    ];
                }
            }

            $structured = is_array($runRec['device_results'] ?? null)
                ? $runRec['device_results']
                : StructuredResultService::buildFromTaskOutput(
                    (string) ($data['output'] ?? ''),
                    $devices,
                    $runRec['before_snapshot'] ?? null,
                    $runRec['after_snapshot'] ?? null,
                    $runRec['validation_result'] ?? null
                );

            $bundle = PluginEcosystemService::buildIncidentEvidenceBundle($runRec, $structured, $devices);

            return response()->json(['ok' => true, 'evidence' => $bundle]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to assemble incident evidence bundle.', 502, ['action' => 'ecosystem.evidence', 'task_id' => $task]);
        }
    }

    /**
     * Human-in-the-Loop AI Remediation Proposal endpoint (Section 5).
     * AI recommends a predefined allowlisted template and prepares its parameters,
     * creating a pending human approval request — NEVER autonomously executing changes.
     */
    public function createAiProposal(
        Request $request,
        TaskService $tasks,
        TemplatePolicyStore $policyStore,
        ChangeApprovalService $approvals,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        if ((bool) config('semaphore.read_only_mode', false)) {
            return response()->json(['ok' => false, 'error' => 'Semaphore plugin is in Read-Only Mode.'], 423);
        }
        Gate::authorize('update', Device::class);

        try {
            $user = $request->user();
            $rawProj = $request->input('project_id', $request->query('project'));
            $proj = $tasks->resolveProjectId(is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null);
            $templateId = (int) $request->input('template_id', 0);

            $tpl = null;
            foreach ($tasks->templates($proj) as $t) {
                if ((int) $t['id'] === $templateId) {
                    $tpl = $t;
                    break;
                }
            }
            if ($tpl === null) {
                throw new InvalidArgumentException('Recommended template was not found in Semaphore.');
            }

            $ids = SemaphorePolicy::parseSelectedDeviceIds($request->input('device_ids'), true) ?? [];
            $authorizedIds = [];
            foreach (Device::query()->hasAccess($user)->whereIn('device_id', $ids)->get(['device_id', 'hostname', 'ip']) as $d) {
                if (Gate::forUser($user)->allows('update', $d)) {
                    $authorizedIds[] = (int) $d->device_id;
                }
            }
            if ($authorizedIds === []) {
                throw new InvalidArgumentException('No authorized target devices found for AI remediation proposal.');
            }

            $policy = TemplatePolicyService::resolveEffectivePolicy($templateId, (string) $tpl['name'], $policyStore->findForTemplate($proj, $templateId));
            $rawTicket = $request->input('change_ticket');
            $meta = ChangeApprovalService::resolveRequestMetadata(
                $policy,
                $ids,
                $authorizedIds,
                is_scalar($rawTicket) ? (string) $rawTicket : null,
            );
            $proposal = PluginEcosystemService::buildAiRemediationProposal($request->all(), $proj, $tpl, $policy, $meta['device_ids']);

            $username = (string) ($user?->username ?: 'user');
            $userId = (int) ($user?->user_id ?? 0);

            $approval = $approvals->createRequest([
                'project_id' => $proj,
                'template_id' => $templateId,
                'template_name' => "[AI Proposal] {$proposal['template_name']}",
                'risk_level' => $meta['risk_level'],
                'required_approvals' => $meta['required_approvals'],
                'change_ticket' => $meta['change_ticket'],
                'requester_user_id' => $userId,
                'requester_username' => "{$username} (via librenms-ai)",
                'target_summary' => substr($proposal['rationale'].' | Sources: '.implode(', ', $proposal['evidence_sources']), 0, 255),
                'payload' => [
                    'device_ids' => $proposal['device_ids'],
                    'prepared_params' => $proposal['prepared_params'],
                    'evidence_sources' => $proposal['evidence_sources'],
                ],
            ]);

            AuditLogger::recordResourceChange($username, 'submitted AI remediation proposal for human approval', 'approval', (int) ($approval['id'] ?? 0));

            return response()->json([
                'ok' => true,
                'autonomous_execution_allowed' => false,
                'requires_human_approval' => true,
                'proposal' => $proposal,
                'approval' => $approval,
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to create AI remediation proposal.', 502, ['action' => 'ecosystem.ai_proposal']);
        }
    }
}
