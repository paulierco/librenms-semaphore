<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\PlaybookViewerService;
use LibreNMS\Plugins\Semaphore\Services\RunPresetStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use LibreNMS\Plugins\Semaphore\Services\TaskAuthorizationService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;

/**
 * Template detail page (C4) and read-only Playbook Viewer endpoints (B1).
 */
final class SemaphorePlaybookController
{
    public function show(
        int $template,
        Request $request,
        TaskService $service,
        TaskAuthorizationService $taskAuth,
        TemplatePolicyStore $policyStore,
        PlaybookViewerService $viewer,
    ): mixed {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);
        if ($template <= 0 || ! SemaphorePolicy::isTemplateAllowed($template)) {
            abort(404);
        }

        $user = $request->user();
        $rawProj = $request->query('project');
        $proj = $service->resolveProjectId(is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null);
        $tpl = null;
        foreach ($service->templates($proj) as $t) {
            if ((int) $t['id'] === $template) {
                $tpl = $t;
                break;
            }
        }
        if ($tpl === null) {
            abort(404);
        }

        $policy = TemplatePolicyService::resolveEffectivePolicy(
            $template,
            (string) $tpl['name'],
            $policyStore->findForTemplate($proj, $template)
        );
        $history = $taskAuth->filterVisibleTasks(
            $user,
            $proj,
            array_values(array_filter(
                $service->recentTasks([$tpl], 50, $proj),
                static fn (array $t): bool => (int) ($t['template_id'] ?? 0) === $template
            ))
        );
        $successCount = count(array_filter($history, static fn (array $t): bool => ($t['status'] ?? '') === 'success'));
        $successRate = count($history) > 0 ? round(($successCount / count($history)) * 100, 1) : null;

        return response()->view('semaphore::templates.show', [
            'projectId' => $proj,
            'template' => $tpl,
            'policy' => $policy,
            'history' => $history,
            'successRate' => $successRate,
            'playbookEnabled' => $viewer->isEnabled(),
            'canRun' => Gate::allows('update', Device::class),
            'presets' => app(RunPresetStore::class)->listVisible((int) ($user->user_id ?? 0), $proj, $template, 30),
        ]);
    }

    public function tree(
        int $template,
        Request $request,
        TaskService $service,
        PlaybookViewerService $viewer,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);
        if (! $viewer->isEnabled()) {
            return response()->json(['ok' => false, 'error' => 'Playbook viewer is disabled (SEMAPHORE_PLAYBOOK_VIEWER=false).'], 404);
        }
        if ($template <= 0 || ! SemaphorePolicy::isTemplateAllowed($template)) {
            return response()->json(['ok' => false, 'error' => 'Template not allowed or not found.'], 404);
        }

        try {
            $rawProj = $request->query('project');
            $proj = $service->resolveProjectId(is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null);
            $tpl = $this->findTemplate($service, $template, $proj);
            $repoId = (int) ($tpl['repository_id'] ?? $request->query('repo', '0'));
            if ($repoId <= 0) {
                return response()->json(['ok' => false, 'error' => 'Template has no associated repository ID.'], 422);
            }

            return response()->json(['ok' => true] + $viewer->tree($repoId));
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to load playbook repository tree.', 502, ['action' => 'playbook.tree']);
        }
    }

    public function file(
        int $template,
        Request $request,
        TaskService $service,
        PlaybookViewerService $viewer,
    ): JsonResponse {
        abort_unless(SemaphoreServiceProvider::isEnabled() && SemaphoreServiceProvider::isConfigured(), 404);
        Gate::authorize('viewAny', Device::class);
        if (! $viewer->isEnabled()) {
            return response()->json(['ok' => false, 'error' => 'Playbook viewer is disabled (SEMAPHORE_PLAYBOOK_VIEWER=false).'], 404);
        }
        if ($template <= 0 || ! SemaphorePolicy::isTemplateAllowed($template)) {
            return response()->json(['ok' => false, 'error' => 'Template not allowed or not found.'], 404);
        }

        try {
            $rawProj = $request->query('project');
            $proj = $service->resolveProjectId(is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null);
            $tpl = $this->findTemplate($service, $template, $proj);
            $repoId = (int) ($tpl['repository_id'] ?? $request->query('repo', '0'));
            $path = is_string($request->query('path')) ? (string) $request->query('path') : '';
            if ($repoId <= 0) {
                return response()->json(['ok' => false, 'error' => 'Template has no associated repository ID.'], 422);
            }

            return response()->json(['ok' => true] + $viewer->file($repoId, $path));
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to load playbook file.', 502, ['action' => 'playbook.file']);
        }
    }

    /** @return array<string,mixed> */
    private function findTemplate(TaskService $service, int $templateId, int $projectId): array
    {
        foreach ($service->templates($projectId) as $tpl) {
            if ((int) $tpl['id'] === $templateId) {
                return $tpl;
            }
        }
        throw new InvalidArgumentException('Selected template was not found in Semaphore.');
    }
}
