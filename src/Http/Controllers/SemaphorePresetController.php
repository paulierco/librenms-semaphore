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
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\RunPresetStore;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;

/**
 * CRUD endpoints for personal and shared run presets (Finding B2).
 */
final class SemaphorePresetController
{
    public function index(Request $request, RunPresetStore $store): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);

        $userId = (int) ($request->user()->user_id ?? 0);
        $rawProj = $request->query('project');
        $rawTpl = $request->query('template_id');
        $proj = is_scalar($rawProj) && ctype_digit((string) $rawProj) ? (int) $rawProj : null;
        $tpl = is_scalar($rawTpl) && ctype_digit((string) $rawTpl) ? (int) $rawTpl : null;

        return response()->json([
            'ok' => true,
            'presets' => $store->listVisible($userId, $proj, $tpl),
        ]);
    }

    public function store(Request $request, RunPresetStore $store): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        if ((bool) config('semaphore.read_only_mode', false)) {
            return response()->json(['ok' => false, 'error' => 'Semaphore plugin is in Read-Only Mode.'], 423);
        }
        Gate::authorize('update', Device::class);

        try {
            $user = $request->user();
            $userId = (int) ($user->user_id ?? 0);
            $username = (string) ($user?->username ?: 'user');
            $canShare = Gate::allows('plugin.admin') && (bool) config('semaphore.manage_project', false);
            $templateId = (int) $request->input('template_id', 0);
            if ($templateId <= 0 || ! SemaphorePolicy::isTemplateAllowed($templateId)) {
                throw new InvalidArgumentException('Selected template is invalid or not allowed.');
            }

            $created = $store->create($request->all(), $userId, $username, $canShare);
            AuditLogger::recordResourceChange($username, 'created run preset', 'preset', (int) ($created['id'] ?? 0));

            return response()->json(['ok' => true, 'preset' => $created], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to save run preset.', 502, ['action' => 'preset.store']);
        }
    }

    public function destroy(int $preset, Request $request, RunPresetStore $store): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        if ((bool) config('semaphore.read_only_mode', false)) {
            return response()->json(['ok' => false, 'error' => 'Semaphore plugin is in Read-Only Mode.'], 423);
        }
        Gate::authorize('update', Device::class);

        try {
            $user = $request->user();
            $userId = (int) ($user->user_id ?? 0);
            $username = (string) ($user?->username ?: 'user');
            $canShare = Gate::allows('plugin.admin') && (bool) config('semaphore.manage_project', false);
            if (! $store->delete($preset, $userId, $canShare)) {
                return response()->json(['ok' => false, 'error' => 'Preset not found.'], 404);
            }
            AuditLogger::recordResourceChange($username, 'deleted run preset', 'preset', $preset);

            return response()->json(['ok' => true]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 403);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Failed to delete run preset.', 502, ['action' => 'preset.destroy']);
        }
    }
}
