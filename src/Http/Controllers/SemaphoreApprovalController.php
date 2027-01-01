<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
use LibreNMS\Plugins\Semaphore\Services\AutomationRbacService;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;

final class SemaphoreApprovalController
{
    public function store(
        Request $request,
        TaskService $tasks,
        ChangeApprovalService $approvals,
        TemplatePolicyStore $policyStore,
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
            if ($templateId <= 0 || ! SemaphorePolicy::isTemplateAllowed($templateId)) {
                throw new InvalidArgumentException('Selected template is invalid or not allowed.');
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

            $ids = SemaphorePolicy::parseSelectedDeviceIds($request->input('device_ids'), true) ?? [];
            $authorizedIds = [];
            $authorizedHosts = [];
            foreach (Device::query()->hasAccess($user)->whereIn('device_id', $ids)->get(['device_id', 'hostname']) as $d) {
                if (Gate::forUser($user)->allows('update', $d)) {
                    $authorizedIds[] = (int) $d->device_id;
                    $authorizedHosts[] = (string) $d->hostname;
                }
            }
            sort($authorizedHosts, SORT_NATURAL | SORT_FLAG_CASE);

            // Authoritatively derive risk_level & required_approvals from template policy (never trust client input),
            // reject any unauthorized device IDs with 422 instead of silently dropping, and validate change_ticket.
            $policy = TemplatePolicyService::resolveEffectivePolicy(
                $templateId,
                (string) $tpl['name'],
                $policyStore->findForTemplate($proj, $templateId)
            );
            $rawTicket = $request->input('change_ticket');
            $meta = ChangeApprovalService::resolveRequestMetadata(
                $policy,
                $ids,
                $authorizedIds,
                is_scalar($rawTicket) ? (string) $rawTicket : null,
            );

            $rawSurvey = is_array($request->input('survey')) ? $request->input('survey') : [];
            $survey = SemaphorePolicy::validateSurveyVars($tpl['surveyVars'] ?? [], $rawSurvey);
            $gitBranch = SemaphorePolicy::validateGitBranch((string) $request->input('git_branch', ''));
            $tags = SemaphorePolicy::validateTags((string) $request->input('tags', ''));
            $skipTags = SemaphorePolicy::validateTags((string) $request->input('skip_tags', ''));
            $maintMinutes = SemaphorePolicy::validateMaintenanceMinutes($request->input('maintenance_minutes', 0));
            $reason = is_string($request->input('reason')) ? trim((string) $request->input('reason')) : '';
            if (strlen($reason) > 500) {
                $reason = substr($reason, 0, 500);
            }

            $approvalType = strtolower(trim((string) $request->input('approval_type', ChangeApprovalService::TYPE_SINGLE)));
            $planHash = is_string($request->input('plan_hash')) ? trim((string) $request->input('plan_hash')) : '';

            $username = (string) ($user?->username ?: 'user');
            $userId = (int) ($user?->user_id ?? 0);
            $created = $approvals->createRequest([
                'project_id' => $proj,
                'template_id' => $templateId,
                'template_name' => (string) $tpl['name'],
                'risk_level' => $meta['risk_level'],
                'required_approvals' => $meta['required_approvals'],
                'approval_type' => $approvalType,
                'plan_hash' => $planHash !== '' ? $planHash : null,
                'change_ticket' => $meta['change_ticket'],
                'requester_user_id' => $userId,
                'requester_username' => $username,
                'target_summary' => count($meta['device_ids']).' device(s)',
                'reason' => $reason !== '' ? $reason : null,
                'payload' => [
                    'device_ids' => $meta['device_ids'],
                    'target_hostnames' => $authorizedHosts,
                    'reason' => $reason !== '' ? $reason : null,
                    'prepared_params' => [
                        'dry_run' => (bool) $request->boolean('dry_run', false),
                        'diff' => (bool) $request->boolean('diff', false),
                        'tags' => $tags,
                        'skip_tags' => $skipTags,
                        'git_branch' => $gitBranch,
                        'survey' => $survey,
                        'maintenance_minutes' => $maintMinutes,
                    ],
                ],
            ]);
            AuditLogger::recordResourceChange($username, 'requested change approval', 'approval', (int) ($created['id'] ?? 0));

            return response()->json(['ok' => true, 'approval' => $created], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to create change approval request.', 502, ['action' => 'approval.store']);
        }
    }

    public function index(Request $request, ChangeApprovalService $approvals, TaskAuthorizationService $taskAuth): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);

        $rawProj = $request->query('project');
        $proj = is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null;
        $user = $request->user();
        $recent = $approvals->recent($proj, 40);
        $allDevIds = [];
        foreach ($recent as $a) {
            foreach (is_array($a['device_ids'] ?? null) ? $a['device_ids'] : [] as $id) {
                $allDevIds[(int) $id] = (int) $id;
            }
        }
        $visibleMap = $user !== null ? $taskAuth->visibleDeviceIdMap($user, array_values($allDevIds)) : [];
        $visible = array_values(array_filter(
            $recent,
            static function (array $a) use ($visibleMap, $user): bool {
                $ids = is_array($a['device_ids'] ?? null) ? $a['device_ids'] : [];
                $owner = (int) ($a['requester_user_id'] ?? $a['user_id'] ?? 0);

                return $user !== null && TaskAuthorizationService::canViewFromVisibleMap($user, $visibleMap, $ids, $owner);
            }
        ));

        return response()->json(['ok' => true, 'approvals' => $visible]);
    }

    public function approve(int $approval, Request $request, ChangeApprovalService $approvals, AutomationRbacService $rbac): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        $this->authorizeApprover($request->user(), $rbac);

        try {
            $user = $request->user();
            $username = (string) ($user?->username ?: 'approver');
            $userId = (int) ($user?->user_id ?? 0);
            $note = is_string($request->input('note')) ? $request->input('note') : null;
            $updated = $approvals->approve($approval, $userId, $username, $note);
            AuditLogger::recordResourceChange($username, 'approved change request', 'approval', $approval);

            return response()->json(['ok' => true, 'approval' => $updated]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to approve change request.', 502, ['action' => 'approval.approve']);
        }
    }

    public function reject(int $approval, Request $request, ChangeApprovalService $approvals, AutomationRbacService $rbac): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        $this->authorizeApprover($request->user(), $rbac);

        try {
            $username = (string) ($request->user()?->username ?: 'approver');
            $note = is_string($request->input('note')) ? $request->input('note') : null;
            $updated = $approvals->reject($approval, $username, $note);
            AuditLogger::recordResourceChange($username, 'rejected change request', 'approval', $approval);

            return response()->json(['ok' => true, 'approval' => $updated]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to reject change request.', 502, ['action' => 'approval.reject']);
        }
    }

    public function storeRole(Request $request, AutomationRbacService $rbac): JsonResponse|RedirectResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        try {
            $userId = (int) $request->input('user_id', 0);
            $username = trim((string) $request->input('username', ''));
            $role = trim((string) $request->input('role', 'noc'));
            $scope = [
                'allowed_projects' => $this->csvInts((string) $request->input('allowed_projects', '')),
                'allowed_os' => $this->csvStrings((string) $request->input('allowed_os', '')),
                'allowed_locations' => $this->csvStrings((string) $request->input('allowed_locations', '')),
                'max_risk' => trim((string) $request->input('max_risk', '')),
            ];
            $saved = $rbac->assignRole($userId, $username !== '' ? $username : "user-{$userId}", $role, $scope);
            $actor = (string) ($request->user()?->username ?: 'admin');
            AuditLogger::recordResourceChange($actor, "assigned RBAC role '{$saved['role']}' to", 'user', $userId);

            if ($request->expectsJson()) {
                return response()->json(['ok' => true, 'role' => $saved]);
            }

            return redirect()->back()->with('semaphore_settings_saved', "Assigned automation role '{$saved['role']}' to {$saved['username']} (#{$userId}).");
        } catch (InvalidArgumentException $e) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            return redirect()->back()->withInput()->with('semaphore_settings_error', $e->getMessage());
        }
    }

    public function destroyRole(int $user, Request $request, AutomationRbacService $rbac): JsonResponse|RedirectResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        $rbac->removeRole($user);
        $actor = (string) ($request->user()?->username ?: 'admin');
        AuditLogger::recordResourceChange($actor, 'removed RBAC role for', 'user', $user);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->back()->with('semaphore_settings_saved', "Removed custom automation role for user #{$user}.");
    }

    private function authorizeApprover(?object $user, AutomationRbacService $rbac): void
    {
        if (Gate::allows('plugin.admin')) {
            return;
        }
        $userId = (int) ($user?->user_id ?? 0);
        $assigned = $rbac->findForUser($userId);
        if ($assigned !== null && AutomationRbacService::evaluate($assigned['role'], 'approve_changes')['decision'] === 'allow') {
            return;
        }
        abort(403, 'Only Senior Engineers or LibreNMS Admins can approve or reject automation change requests.');
    }

    /** @return list<int> */
    private function csvInts(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $p) {
            $p = trim($p);
            if ($p !== '' && ctype_digit($p) && (int) $p > 0) {
                $out[(int) $p] = true;
            }
        }

        return array_keys($out);
    }

    /** @return list<string> */
    private function csvStrings(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $p) {
            $p = trim($p);
            if ($p !== '') {
                $out[$p] = true;
            }
        }

        return array_keys($out);
    }
}
