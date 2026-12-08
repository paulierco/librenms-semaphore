<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;

final class SemaphorePolicyController
{
    public function index(TemplatePolicyStore $store): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        return response()->json(['ok' => true, 'policies' => $store->all()]);
    }

    public function store(Request $request, TemplatePolicyStore $store): JsonResponse|RedirectResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        try {
            $rawSpec = is_string($request->input('policy_spec')) ? trim($request->input('policy_spec')) : '';
            $validated = $rawSpec !== ''
                ? TemplatePolicyService::parseYamlOrJson($rawSpec)
                : TemplatePolicyService::validatePolicyInput($request->all());

            $saved = $store->upsert($validated);
            $username = (string) ($request->user()?->username ?: 'admin');
            AuditLogger::recordResourceChange($username, 'updated risk/compatibility policy for', 'template', (int) $saved['template_id']);

            if ($request->expectsJson()) {
                return response()->json(['ok' => true, 'policy' => $saved]);
            }

            return redirect()->back()->with('semaphore_settings_saved', "Saved risk & compatibility policy for template #{$saved['template_id']} ({$saved['risk_level']}).");
        } catch (InvalidArgumentException $e) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            return redirect()->back()->withInput()->with('semaphore_settings_error', $e->getMessage());
        } catch (\Throwable $e) {
            if ($request->expectsJson()) {
                return ErrorSanitizer::json($e, 'Failed to save template policy.', 500, ['action' => 'policy.store']);
            }
            $cap = ErrorSanitizer::capture($e, 'Failed to save template policy.', ['action' => 'policy.store']);

            return redirect()->back()->withInput()->with('semaphore_settings_error', $cap['message']);
        }
    }

    public function destroy(int $template, Request $request, TemplatePolicyStore $store): JsonResponse|RedirectResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        $projectId = max(0, (int) $request->input('project_id', 0));
        $store->delete($projectId, $template);
        $username = (string) ($request->user()?->username ?: 'admin');
        AuditLogger::recordResourceChange($username, 'deleted risk/compatibility policy for', 'template', $template);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->back()->with('semaphore_settings_saved', "Removed explicit policy override for template #{$template}.");
    }
}
