<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreApprovalController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreAssetController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreCalendarController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreComplianceController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreDeviceController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreEcosystemController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreFirmwareController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreGlobalController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreInventoryController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreManageController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphorePlanController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphorePlaybookController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphorePresetController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphorePolicyController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreRolloutController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreReportController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreSettingsController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreTaskController;
use LibreNMS\Plugins\Semaphore\Http\Controllers\SemaphoreTimelineController;
use LibreNMS\Plugins\Semaphore\Http\Middleware\EnsureNotReadOnly;

Route::middleware(['web', 'auth', EnsureNotReadOnly::class])->group(function (): void {
    Route::get('/device/{device}/semaphore', SemaphoreDeviceController::class)
        ->whereNumber('device')
        ->name('device.semaphore');

    Route::get('/plugin/semaphore/assets/{file}', [SemaphoreAssetController::class, 'script'])
        ->where('file', '[a-z0-9-]+\.js')
        ->name('semaphore.asset');

    Route::get('/plugin/semaphore', SemaphoreGlobalController::class)
        ->name('semaphore.global');

    Route::get('/plugin/semaphore/settings', [SemaphoreSettingsController::class, 'show'])
        ->name('semaphore.settings');
    Route::post('/plugin/semaphore/settings', [SemaphoreSettingsController::class, 'update'])
        ->name('semaphore.settings.update');
    Route::post('/plugin/semaphore/settings/reset', [SemaphoreSettingsController::class, 'reset'])
        ->name('semaphore.settings.reset');
    Route::post('/plugin/semaphore/settings/test', [SemaphoreSettingsController::class, 'test'])
        ->name('semaphore.settings.test');
    // Intentionally NOT in EnsureNotReadOnly::ALLOW_LIST: blocked in read-only mode.
    Route::post('/plugin/semaphore/settings/notifications/test', [SemaphoreSettingsController::class, 'testNotification'])
        ->name('semaphore.settings.notifications.test');

    Route::get('/plugin/semaphore/policies', [SemaphorePolicyController::class, 'index'])
        ->name('semaphore.policies.index');
    Route::post('/plugin/semaphore/policies', [SemaphorePolicyController::class, 'store'])
        ->name('semaphore.policies.store');
    Route::delete('/plugin/semaphore/policies/{template}', [SemaphorePolicyController::class, 'destroy'])
        ->whereNumber('template')
        ->name('semaphore.policies.destroy');

    Route::post('/plugin/semaphore/device/{device}/run', [SemaphoreTaskController::class, 'runDevice'])
        ->whereNumber('device')
        ->name('semaphore.device.run');

    Route::post('/plugin/semaphore/device/{device}/rediscover', [SemaphoreTaskController::class, 'rediscover'])
        ->whereNumber('device')
        ->name('semaphore.device.rediscover');

    Route::get('/plugin/semaphore/device/{device}/timeline', [SemaphoreTimelineController::class, 'show'])
        ->whereNumber('device')
        ->name('semaphore.device.timeline');

    Route::post('/plugin/semaphore/group/{group}/run', [SemaphoreTaskController::class, 'runGroup'])
        ->whereNumber('group')
        ->name('semaphore.group.run');

    Route::post('/plugin/semaphore/adhoc/run', [SemaphoreTaskController::class, 'runAdhoc'])
        ->name('semaphore.adhoc.run');

    Route::post('/plugin/semaphore/preflight', [SemaphoreTaskController::class, 'preflight'])
        ->name('semaphore.preflight');

    Route::post('/plugin/semaphore/evaluate', [SemaphoreTaskController::class, 'evaluate'])
        ->name('semaphore.evaluate');

    Route::post('/plugin/semaphore/tasks/{task}/validate', [SemaphoreTaskController::class, 'validateTask'])
        ->whereNumber('task')
        ->name('semaphore.tasks.validate');

    Route::get('/plugin/semaphore/tasks/{task}/results', [SemaphoreTaskController::class, 'results'])
        ->whereNumber('task')
        ->name('semaphore.tasks.results');

    Route::post('/plugin/semaphore/tasks/{task}/results/persist', [SemaphoreTaskController::class, 'persistResults'])
        ->whereNumber('task')
        ->name('semaphore.tasks.results.persist');

    Route::post('/plugin/semaphore/tasks/{task}/retry-failed', [SemaphoreTaskController::class, 'retryFailed'])
        ->whereNumber('task')
        ->name('semaphore.tasks.retry_failed');

    Route::get('/plugin/semaphore/tasks/{task}/oxidized-diff', [SemaphoreTaskController::class, 'oxidizedDiff'])
        ->whereNumber('task')
        ->name('semaphore.tasks.oxidized_diff');

    // Topology-Aware Automated Rolling Deployments (3.1 & 3.2)
    Route::get('/plugin/semaphore/rollouts', [SemaphoreRolloutController::class, 'index'])
        ->name('semaphore.rollouts.index');
    Route::post('/plugin/semaphore/rollouts/preview', [SemaphoreRolloutController::class, 'preview'])
        ->name('semaphore.rollouts.preview');
    Route::post('/plugin/semaphore/rollouts', [SemaphoreRolloutController::class, 'store'])
        ->name('semaphore.rollouts.store');
    Route::post('/plugin/semaphore/rollouts/{rollout}/advance', [SemaphoreRolloutController::class, 'advance'])
        ->whereNumber('rollout')
        ->name('semaphore.rollouts.advance');
    Route::post('/plugin/semaphore/rollouts/{rollout}/approve', [SemaphoreRolloutController::class, 'approve'])
        ->whereNumber('rollout')
        ->name('semaphore.rollouts.approve');
    Route::post('/plugin/semaphore/rollouts/{rollout}/pause', [SemaphoreRolloutController::class, 'pause'])
        ->whereNumber('rollout')
        ->name('semaphore.rollouts.pause');
    Route::post('/plugin/semaphore/rollouts/{rollout}/resume', [SemaphoreRolloutController::class, 'resume'])
        ->whereNumber('rollout')
        ->name('semaphore.rollouts.resume');
    Route::post('/plugin/semaphore/rollouts/{rollout}/retry', [SemaphoreRolloutController::class, 'retry'])
        ->whereNumber('rollout')
        ->name('semaphore.rollouts.retry');
    Route::post('/plugin/semaphore/rollouts/{rollout}/skip', [SemaphoreRolloutController::class, 'skip'])
        ->whereNumber('rollout')
        ->name('semaphore.rollouts.skip');
    Route::post('/plugin/semaphore/rollouts/{rollout}/abort', [SemaphoreRolloutController::class, 'abort'])
        ->whereNumber('rollout')
        ->name('semaphore.rollouts.abort');
    Route::post('/plugin/semaphore/rollouts/{rollout}/rollback', [SemaphoreRolloutController::class, 'rollback'])
        ->whereNumber('rollout')
        ->name('semaphore.rollouts.rollback');

    // Granular Automation RBAC (3.7) & Change Approval Workflow (3.8)
    Route::get('/plugin/semaphore/approvals', [SemaphoreApprovalController::class, 'index'])
        ->name('semaphore.approvals.index');
    Route::post('/plugin/semaphore/approvals', [SemaphoreApprovalController::class, 'store'])
        ->name('semaphore.approvals.store');
    Route::post('/plugin/semaphore/approvals/{approval}/approve', [SemaphoreApprovalController::class, 'approve'])
        ->whereNumber('approval')
        ->name('semaphore.approvals.approve');
    Route::post('/plugin/semaphore/approvals/{approval}/reject', [SemaphoreApprovalController::class, 'reject'])
        ->whereNumber('approval')
        ->name('semaphore.approvals.reject');
    Route::post('/plugin/semaphore/rbac/roles', [SemaphoreApprovalController::class, 'storeRole'])
        ->name('semaphore.rbac.roles.store');
    Route::delete('/plugin/semaphore/rbac/roles/{user}', [SemaphoreApprovalController::class, 'destroyRole'])
        ->whereNumber('user')
        ->name('semaphore.rbac.roles.destroy');

    // Offline-Importable Firmware Management & Compliance Module (Section 7)
    Route::get('/plugin/semaphore/firmware/report', [SemaphoreFirmwareController::class, 'report'])
        ->name('semaphore.firmware.report');
    Route::post('/plugin/semaphore/firmware/policies', [SemaphoreFirmwareController::class, 'store'])
        ->name('semaphore.firmware.store');
    Route::post('/plugin/semaphore/firmware/import', [SemaphoreFirmwareController::class, 'import'])
        ->name('semaphore.firmware.import');
    Route::get('/plugin/semaphore/firmware/export', [SemaphoreFirmwareController::class, 'export'])
        ->name('semaphore.firmware.export');
    Route::delete('/plugin/semaphore/firmware/policies/{policy}', [SemaphoreFirmwareController::class, 'destroy'])
        ->whereNumber('policy')
        ->name('semaphore.firmware.destroy');
    Route::get('/plugin/semaphore/firmware/plan/{device}', [SemaphoreCalendarController::class, 'upgradePlan'])
        ->whereNumber('device')
        ->name('semaphore.firmware.plan');

    // Site-Level Change Calendars (4.9)
    Route::get('/plugin/semaphore/calendars', [SemaphoreCalendarController::class, 'index'])
        ->name('semaphore.calendars.index');
    Route::post('/plugin/semaphore/calendars', [SemaphoreCalendarController::class, 'store'])
        ->name('semaphore.calendars.store');
    Route::delete('/plugin/semaphore/calendars/{calendar}', [SemaphoreCalendarController::class, 'destroy'])
        ->whereNumber('calendar')
        ->name('semaphore.calendars.destroy');

    // Cross-Plugin Ecosystem Integration & Human-in-the-Loop AI Proposals (Section 5)
    Route::get('/plugin/semaphore/ecosystem/device/{device}', [SemaphoreEcosystemController::class, 'deviceContext'])
        ->whereNumber('device')
        ->name('semaphore.ecosystem.device');
    Route::get('/plugin/semaphore/tasks/{task}/evidence', [SemaphoreEcosystemController::class, 'taskEvidence'])
        ->whereNumber('task')
        ->name('semaphore.tasks.evidence');
    Route::post('/plugin/semaphore/ai/proposals', [SemaphoreEcosystemController::class, 'createAiProposal'])
        ->name('semaphore.ai.proposals.create');

    // Configuration Compliance (4.1), Per-Port Automation (4.2), Live ServiceNow Verify, Prometheus Metrics & Change Reports
    Route::get('/plugin/semaphore/compliance/report', [SemaphoreComplianceController::class, 'report'])
        ->name('semaphore.compliance.report');
    Route::post('/plugin/semaphore/compliance/ingest/{task}', [SemaphoreComplianceController::class, 'ingestAuditTask'])
        ->whereNumber('task')
        ->name('semaphore.compliance.ingest');
    Route::post('/plugin/semaphore/device/{device}/port/{port}/run', [SemaphoreComplianceController::class, 'runPortAction'])
        ->whereNumber(['device', 'port'])
        ->name('semaphore.port.run');
    Route::post('/plugin/semaphore/servicenow/verify', [SemaphoreComplianceController::class, 'verifyServiceNow'])
        ->name('semaphore.servicenow.verify');
    Route::get('/plugin/semaphore/metrics', [SemaphoreComplianceController::class, 'metrics'])
        ->name('semaphore.metrics');
    Route::get('/plugin/semaphore/reports/changes', [SemaphoreComplianceController::class, 'changeReport'])
        ->name('semaphore.reports.changes');

    // Immutable Execution Plans (2.2 #6) & Firmware Campaign Management (2.2 #7)
    Route::get('/plugin/semaphore/plans', [SemaphorePlanController::class, 'index'])
        ->name('semaphore.plans.index');
    Route::post('/plugin/semaphore/plans', [SemaphorePlanController::class, 'store'])
        ->name('semaphore.plans.store');
    Route::post('/plugin/semaphore/plans/{plan}/verify', [SemaphorePlanController::class, 'verify'])
        ->whereNumber('plan')
        ->name('semaphore.plans.verify');
    Route::get('/plugin/semaphore/firmware/campaigns', [SemaphorePlanController::class, 'campaigns'])
        ->name('semaphore.firmware.campaigns');
    Route::get('/plugin/semaphore/nac/campaign', [SemaphorePlanController::class, 'nacCampaign'])
        ->name('semaphore.nac.campaign');
    Route::get('/plugin/semaphore/tasks/{task}/evidence-report', [SemaphorePlanController::class, 'evidenceReport'])
        ->whereNumber('task')
        ->name('semaphore.tasks.evidence_report');

    Route::post('/plugin/semaphore/maintenance/{schedule}/end', [SemaphoreTaskController::class, 'endMaintenance'])
        ->whereNumber('schedule')
        ->name('semaphore.maintenance.end');

    Route::get('/plugin/semaphore/tasks/{task}', [SemaphoreTaskController::class, 'show'])
        ->whereNumber('task')
        ->name('semaphore.tasks.show');

    Route::get('/plugin/semaphore/tasks/{task}/download', [SemaphoreTaskController::class, 'download'])
        ->whereNumber('task')
        ->name('semaphore.tasks.download');

    Route::get('/plugin/semaphore/tasks/{task}/reports', [SemaphoreReportController::class, 'reports'])
        ->whereNumber('task')
        ->name('semaphore.tasks.reports');

    Route::get('/plugin/semaphore/tasks/{task}/reports/file', [SemaphoreReportController::class, 'file'])
        ->whereNumber('task')
        ->name('semaphore.tasks.report_file');

    Route::post('/plugin/semaphore/tasks/{task}/stop', [SemaphoreTaskController::class, 'stop'])
        ->whereNumber('task')
        ->name('semaphore.tasks.stop');

    Route::delete('/plugin/semaphore/tasks/{task}', [SemaphoreTaskController::class, 'destroyTask'])
        ->whereNumber('task')
        ->name('semaphore.tasks.destroy');

    Route::post('/plugin/semaphore/templates/{template}/stop-all', [SemaphoreTaskController::class, 'stopTemplateTasks'])
        ->whereNumber('template')
        ->name('semaphore.templates.stop_all');

    Route::get('/plugin/semaphore/history', [SemaphoreTaskController::class, 'history'])
        ->name('semaphore.history');

    Route::get('/plugin/semaphore/templates/{template}/tasks', [SemaphoreTaskController::class, 'templateTasks'])
        ->whereNumber('template')
        ->name('semaphore.templates.tasks');

    // Template Detail Page (C4) & Read-Only Playbook Viewer (B1)
    Route::get('/plugin/semaphore/templates/{template}', [SemaphorePlaybookController::class, 'show'])
        ->whereNumber('template')
        ->name('semaphore.templates.show');
    Route::get('/plugin/semaphore/templates/{template}/playbook/tree', [SemaphorePlaybookController::class, 'tree'])
        ->whereNumber('template')
        ->name('semaphore.templates.playbook.tree');
    Route::get('/plugin/semaphore/templates/{template}/playbook/file', [SemaphorePlaybookController::class, 'file'])
        ->whereNumber('template')
        ->name('semaphore.templates.playbook.file');

    // Saved Run Presets (B2)
    Route::get('/plugin/semaphore/presets', [SemaphorePresetController::class, 'index'])
        ->name('semaphore.presets.index');
    Route::post('/plugin/semaphore/presets', [SemaphorePresetController::class, 'store'])
        ->name('semaphore.presets.store');
    Route::delete('/plugin/semaphore/presets/{preset}', [SemaphorePresetController::class, 'destroy'])
        ->whereNumber('preset')
        ->name('semaphore.presets.destroy');

    Route::get('/plugin/semaphore/backup', [SemaphoreTaskController::class, 'projectBackup'])
        ->name('semaphore.backup');

    Route::post('/plugin/semaphore/schedules', [SemaphoreTaskController::class, 'storeSchedule'])
        ->name('semaphore.schedules.store');

    Route::post('/plugin/semaphore/schedules/{schedule}/toggle', [SemaphoreTaskController::class, 'toggleSchedule'])
        ->whereNumber('schedule')
        ->name('semaphore.schedules.toggle');

    Route::delete('/plugin/semaphore/schedules/{schedule}', [SemaphoreTaskController::class, 'destroySchedule'])
        ->whereNumber('schedule')
        ->name('semaphore.schedules.destroy');

    // Full Semaphore Project & Resource CRUD (read-write/admin + SEMAPHORE_MANAGE_PROJECT=true).
    Route::post('/plugin/semaphore/templates', [SemaphoreManageController::class, 'storeTemplate'])
        ->name('semaphore.templates.store');
    Route::put('/plugin/semaphore/templates/{template}', [SemaphoreManageController::class, 'updateTemplate'])
        ->whereNumber('template')
        ->name('semaphore.templates.update');
    Route::delete('/plugin/semaphore/templates/{template}', [SemaphoreManageController::class, 'destroyTemplate'])
        ->whereNumber('template')
        ->name('semaphore.templates.destroy');

    Route::post('/plugin/semaphore/views', [SemaphoreManageController::class, 'storeView'])
        ->name('semaphore.views.store');
    Route::delete('/plugin/semaphore/views/{view}', [SemaphoreManageController::class, 'destroyView'])
        ->whereNumber('view')
        ->name('semaphore.views.destroy');

    Route::post('/plugin/semaphore/repositories', [SemaphoreManageController::class, 'storeRepository'])
        ->name('semaphore.repositories.store');
    Route::put('/plugin/semaphore/repositories/{repository}', [SemaphoreManageController::class, 'updateRepository'])
        ->whereNumber('repository')
        ->name('semaphore.repositories.update');
    Route::delete('/plugin/semaphore/repositories/{repository}', [SemaphoreManageController::class, 'destroyRepository'])
        ->whereNumber('repository')
        ->name('semaphore.repositories.destroy');

    Route::post('/plugin/semaphore/inventories', [SemaphoreManageController::class, 'storeInventory'])
        ->name('semaphore.inventories.store');
    Route::post('/plugin/semaphore/inventories/sync-group', [SemaphoreManageController::class, 'syncGroupInventory'])
        ->name('semaphore.inventories.sync');
    Route::put('/plugin/semaphore/inventories/{inventory}', [SemaphoreManageController::class, 'updateInventory'])
        ->whereNumber('inventory')
        ->name('semaphore.inventories.update');
    Route::delete('/plugin/semaphore/inventories/{inventory}', [SemaphoreManageController::class, 'destroyInventory'])
        ->whereNumber('inventory')
        ->name('semaphore.inventories.destroy');

    Route::post('/plugin/semaphore/environments', [SemaphoreManageController::class, 'storeEnvironment'])
        ->name('semaphore.environments.store');
    Route::put('/plugin/semaphore/environments/{environment}', [SemaphoreManageController::class, 'updateEnvironment'])
        ->whereNumber('environment')
        ->name('semaphore.environments.update');
    Route::delete('/plugin/semaphore/environments/{environment}', [SemaphoreManageController::class, 'destroyEnvironment'])
        ->whereNumber('environment')
        ->name('semaphore.environments.destroy');

    Route::post('/plugin/semaphore/keys', [SemaphoreManageController::class, 'storeKey'])
        ->name('semaphore.keys.store');
    Route::delete('/plugin/semaphore/keys/{key}', [SemaphoreManageController::class, 'destroyKey'])
        ->whereNumber('key')
        ->name('semaphore.keys.destroy');

    Route::post('/plugin/semaphore/integrations', [SemaphoreManageController::class, 'storeIntegration'])
        ->name('semaphore.integrations.store');
    Route::get('/plugin/semaphore/integrations/{integration}/details', [SemaphoreManageController::class, 'integrationDetails'])
        ->whereNumber('integration')
        ->name('semaphore.integrations.details');
    Route::post('/plugin/semaphore/integrations/{integration}/aliases', [SemaphoreManageController::class, 'storeIntegrationAlias'])
        ->whereNumber('integration')
        ->name('semaphore.integrations.aliases.store');
    Route::delete('/plugin/semaphore/integrations/{integration}/aliases/{alias}', [SemaphoreManageController::class, 'destroyIntegrationAlias'])
        ->whereNumber(['integration', 'alias'])
        ->name('semaphore.integrations.aliases.destroy');
    Route::post('/plugin/semaphore/integrations/{integration}/matchers', [SemaphoreManageController::class, 'storeIntegrationMatcher'])
        ->whereNumber('integration')
        ->name('semaphore.integrations.matchers.store');
    Route::delete('/plugin/semaphore/integrations/{integration}/matchers/{matcher}', [SemaphoreManageController::class, 'destroyIntegrationMatcher'])
        ->whereNumber(['integration', 'matcher'])
        ->name('semaphore.integrations.matchers.destroy');
    Route::post('/plugin/semaphore/integrations/{integration}/values', [SemaphoreManageController::class, 'storeIntegrationValue'])
        ->whereNumber('integration')
        ->name('semaphore.integrations.values.store');
    Route::delete('/plugin/semaphore/integrations/{integration}/values/{value}', [SemaphoreManageController::class, 'destroyIntegrationValue'])
        ->whereNumber(['integration', 'value'])
        ->name('semaphore.integrations.values.destroy');
    Route::delete('/plugin/semaphore/integrations/{integration}', [SemaphoreManageController::class, 'destroyIntegration'])
        ->whereNumber('integration')
        ->name('semaphore.integrations.destroy');

    Route::post('/plugin/semaphore/runners/{runner}/toggle', [SemaphoreManageController::class, 'toggleRunner'])
        ->whereNumber('runner')
        ->name('semaphore.runners.toggle');
    Route::delete('/plugin/semaphore/runners/{runner}', [SemaphoreManageController::class, 'destroyRunner'])
        ->whereNumber('runner')
        ->name('semaphore.runners.destroy');

    Route::post('/plugin/semaphore/global-users', [SemaphoreManageController::class, 'storeGlobalUser'])
        ->name('semaphore.global_users.store');
    Route::delete('/plugin/semaphore/global-users/{user}', [SemaphoreManageController::class, 'destroyGlobalUser'])
        ->whereNumber('user')
        ->name('semaphore.global_users.destroy');

    Route::post('/plugin/semaphore/tokens', [SemaphoreManageController::class, 'storeApiToken'])
        ->name('semaphore.tokens.store');
    Route::delete('/plugin/semaphore/tokens', [SemaphoreManageController::class, 'destroyApiToken'])
        ->name('semaphore.tokens.destroy');

    Route::put('/plugin/semaphore/project', [SemaphoreManageController::class, 'updateProject'])
        ->name('semaphore.project.update');
    Route::post('/plugin/semaphore/projects', [SemaphoreManageController::class, 'storeProject'])
        ->name('semaphore.projects.store');
    Route::post('/plugin/semaphore/projects/restore', [SemaphoreManageController::class, 'restoreProject'])
        ->name('semaphore.projects.restore');

    Route::post('/plugin/semaphore/users', [SemaphoreManageController::class, 'storeProjectUser'])
        ->name('semaphore.users.store');
    Route::put('/plugin/semaphore/users/{user}', [SemaphoreManageController::class, 'updateProjectUser'])
        ->whereNumber('user')
        ->name('semaphore.users.update');
    Route::delete('/plugin/semaphore/users/{user}', [SemaphoreManageController::class, 'destroyProjectUser'])
        ->whereNumber('user')
        ->name('semaphore.users.destroy');
});

// Opt-in dynamic Ansible inventory feed using LibreNMS's API middleware (auth:sanctum).
// Applies per-device view authorization to every emitted host and group.
Route::middleware(['api'])
    ->get('/plugin/semaphore/inventory', SemaphoreInventoryController::class)
    ->name('semaphore.inventory');
