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
use LibreNMS\Plugins\Semaphore\Services\NotificationService;
use LibreNMS\Plugins\Semaphore\Services\SettingsService;

/**
 * Admin-only settings page & API for configuring Semaphore right inside LibreNMS
 * (Overview -> Plugins -> Semaphore Settings, and Plugin Admin -> Settings).
 */
final class SemaphoreSettingsController
{
    public function show(Request $request, SettingsService $settings): mixed
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        return view('semaphore::settings.index', $settings->viewData($request->user()) + ['embedded' => false]);
    }

    public function update(Request $request, SettingsService $settings): RedirectResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        try {
            $settings->save($request->all());
            $username = (string) ($request->user()?->username ?: 'admin');
            AuditLogger::recordResourceChange($username, 'updated', 'plugin_settings', 0, 'semaphore');

            $redirect = redirect()->back()->with('semaphore_settings_ok', 'Semaphore plugin settings saved.');
            $warnings = $settings->lastSaveWarnings();
            if ($warnings !== []) {
                $redirect->with('semaphore_settings_warn', implode(' ', $warnings));
            }

            return $redirect;
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withInput($request->except('token'))->with('semaphore_settings_err', $e->getMessage());
        } catch (\Throwable $e) {
            $captured = ErrorSanitizer::capture($e, 'Failed to save Semaphore plugin settings.', ['controller' => 'SemaphoreSettingsController']);

            return redirect()->back()->withInput($request->except('token'))->with('semaphore_settings_err', $captured['message']);
        }
    }

    public function reset(Request $request, SettingsService $settings): RedirectResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        $settings->resetToEnv();
        $username = (string) ($request->user()?->username ?: 'admin');
        AuditLogger::recordResourceChange($username, 'reset to .env defaults', 'plugin_settings', 0, 'semaphore');

        return redirect()->back()->with('semaphore_settings_ok', 'Cleared database overrides — Semaphore plugin is now using .env defaults.');
    }

    public function test(Request $request, SettingsService $settings): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        try {
            $result = $settings->testConnection(
                (string) $request->input('url', ''),
                (bool) $request->boolean('allow_http', false),
                is_string($request->input('token')) ? $request->input('token') : null
            );

            return response()->json(['ok' => true] + $result);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ErrorSanitizer::json($e, 'Connection test to Semaphore API failed.', 502, ['controller' => 'SemaphoreSettingsController']);
        }
    }

    public function testNotification(Request $request, NotificationService $notifications): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        $username = (string) ($request->user()?->username ?: 'admin');
        $queued = $notifications->enqueue('test', [
            'template' => 'Test notification',
            'targets' => [],
            'actor' => $username,
            'status' => 'test',
            'url' => '/plugin/semaphore/settings#notifications',
            'detail' => 'Queued from Semaphore Settings → Notifications.',
        ], true);

        if ($queued === 0) {
            return response()->json([
                'ok' => false,
                'error' => 'Configure and save a webhook URL or email recipient first.',
            ], 422);
        }

        AuditLogger::recordResourceChange($username, 'queued test notification', 'plugin_settings', 0, 'semaphore');

        return response()->json([
            'ok' => true,
            'queued' => $queued,
            'message' => "Queued {$queued} test notification(s) for delivery on the next scheduler tick.",
        ]);
    }
}
