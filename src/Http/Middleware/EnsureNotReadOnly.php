<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces emergency Read-Only Mode (`SEMAPHORE_READ_ONLY_MODE=true`) centrally across
 * every state-changing plugin route (POST/PUT/PATCH/DELETE).
 *
 * Only routes explicitly listed in `ALLOW_LIST` remain accessible in read-only mode.
 */
final class EnsureNotReadOnly
{
    /**
     * Explicit route-name allow-list permitted while read-only mode is enabled.
     *
     * @var array<string,string> route_name => reason
     */
    public const ALLOW_LIST = [
        // Admins must be able to save settings to turn read-only mode off.
        'semaphore.settings.update' => 'Allow admins to disable read-only mode.',
        // Read-only connectivity probe on the settings page (no state mutation).
        'semaphore.settings.test' => 'Read-only API connectivity check.',
        // Stopping a running task must stay possible during an incident.
        'semaphore.tasks.stop' => 'Emergency stop for a running task.',
        // Stopping all running tasks for a template must stay possible during an incident.
        'semaphore.templates.stop_all' => 'Emergency stop for template tasks.',
        // Pausing an active rollout must stay possible during an incident.
        'semaphore.rollouts.pause' => 'Safety pause for an active rolling deployment.',
        // Aborting an active rollout must stay possible during an incident.
        'semaphore.rollouts.abort' => 'Safety abort for an active rolling deployment.',
        // Rejecting pending approvals stays allowed so queues can be cleared safely;
        // approving remains blocked because it authorizes new changes.
        'semaphore.approvals.reject' => 'Rejecting pending approvals remains allowed; approving is blocked.',
        // Read-only pre-flight health check (uses POST for device list body, mutates nothing).
        'semaphore.preflight' => 'Read-only pre-flight readiness check.',
        // Read-only dry-evaluate preview for the Review step (mutates nothing, takes no locks).
        'semaphore.evaluate' => 'Read-only Review-step dry evaluation.',
        // Read-only rollout topology preview (uses POST for device list body, mutates nothing).
        'semaphore.rollouts.preview' => 'Read-only rollout wave simulation.',
        // Read-only ServiceNow ticket verification check (mutates nothing).
        'semaphore.servicenow.verify' => 'Read-only ServiceNow change ticket check.',
    ];

    public function handle(Request $request, Closure $next): mixed
    {
        $method = strtoupper($request->getMethod());
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        if (! (bool) config('semaphore.read_only_mode', false)) {
            return $next($request);
        }

        $route = $request->route();
        $routeName = (is_object($route) && method_exists($route, 'getName')) ? (string) $route->getName() : '';
        if ($routeName !== '' && array_key_exists($routeName, self::ALLOW_LIST)) {
            return $next($request);
        }

        $message = 'Semaphore plugin is currently in emergency Read-Only Mode. State-changing actions are disabled.';
        if ($request->expectsJson() || $request->is('plugin/semaphore/*')) {
            return response()->json([
                'ok' => false,
                'error' => $message,
                'error_code' => 'read_only_mode',
            ], 423);
        }

        return response($message, 423);
    }
}
