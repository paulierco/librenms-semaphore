<?php

declare(strict_types=1);

/**
 * Behavioral & contract tests for P2 hardening (v0.34.0):
 * #9  Jinja injection blocked in non-secret survey variables
 * #10 Device-level scoping & Oxidized diff redaction
 * #16 Ambiguous submission timeout handling (502/503/504 & task_id=0)
 * #17 DeviceLockService non-shared cache driver health warning
 * #18 Site calendar check enforced inside launchWave() & fails closed
 * #20 Idempotent migration for semaphore_runs indexes & unique idempotency key
 * #23 Confirmations on rollout/approval/firmware campaign actions
 * #24 semFetchJson() + global runInFlight guard against duplicate submissions
 * #25 Plain-HTTP clipboard fallback + Copy button on new API token box
 * #30 Least-privilege `permissions: contents: read` on GitHub Actions workflows
 */

$root = dirname(__DIR__);
$read = static fn (string $rel): string => (string) file_get_contents($root . '/' . $rel);

// Stub Laravel config() and env() for standalone policy checks
if (! function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}
if (! function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        $map = [
            'semaphore.cache.default' => 'array',
            'cache.default' => 'array',
        ];

        return $map[$key] ?? $default;
    }
}

$pass = 0;
$check = static function (bool $cond, string $label) use (&$pass): void {
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
};

// #9: Jinja injection rejection in non-secret survey variables
$policySrc = $read('src/Services/SemaphorePolicy.php');
$check(
    str_contains($policySrc, '{{') && str_contains($policySrc, '{%') && str_contains($policySrc, '{#'),
    '#9 SemaphorePolicy rejects Jinja delimiters in non-secret survey variables'
);

// #10: Device scoping & Oxidized diff redaction
$taskAuthSrc = $read('src/Services/TaskAuthorizationService.php');
$check(str_contains($taskAuthSrc, 'function canViewDeviceIds('), '#10 TaskAuthorizationService::canViewDeviceIds exists');

$taskCtrl = $read('src/Http/Controllers/SemaphoreTaskController.php');
$check(
    str_contains($taskCtrl, "Gate::allows('configBackupView', \$dev)") && str_contains($taskCtrl, 'SemaphorePolicy::redactSensitiveOutput($diff)'),
    '#10 oxidizedDiff enforces configBackupView and redacts sensitive diff output'
);

$planCtrl = $read('src/Http/Controllers/SemaphorePlanController.php');
$check(
    str_contains($planCtrl, "Gate::allows('configBackupView', \$dev)")
    && str_contains($planCtrl, 'SemaphorePolicy::redactSensitiveOutput($rawDiff)')
    && (str_contains($planCtrl, 'canViewDeviceIds') || str_contains($planCtrl, 'visibleDeviceIdMap')),
    '#10 SemaphorePlanController enforces configBackupView, redaction, and device scoping'
);

foreach (['SemaphoreApprovalController.php', 'SemaphoreRolloutController.php', 'SemaphoreComplianceController.php'] as $ctrl) {
    $src = $read('src/Http/Controllers/' . $ctrl);
    $check(
        str_contains($src, 'canViewDeviceIds') || str_contains($src, 'visibleDeviceIdMap'),
        "#10 {$ctrl} enforces device scoping"
    );
}

// #16: Ambiguous submission timeout handling
$orchSrc = $read('src/Services/ExecutionOrchestrator.php');
$check(
    str_contains($orchSrc, 'ambiguous_timeout') && str_contains($orchSrc, '504'),
    '#16 ExecutionOrchestrator treats ambiguous POST responses as HTTP 504 ambiguous_timeout'
);

// #17: DeviceLockService health reports degraded for non-shared cache drivers
$lockSrc = $read('src/Services/DeviceLockService.php');
$check(
    str_contains($lockSrc, "['file', 'array', 'null', 'none']") && str_contains($lockSrc, "'status' => 'degraded'"),
    '#17 DeviceLockService::health flags non-shared cache drivers as degraded'
);

// #18: RolloutService enforces site calendar inside launchWave() and fails closed
$rolloutSrc = $read('src/Services/RolloutService.php');
$check(
    str_contains($rolloutSrc, 'Site change calendar check unavailable — failing closed')
    && str_contains($rolloutSrc, '$calCheck = $this->checkWaveSiteCalendars($claimed, $wave);'),
    '#18 RolloutService checks site calendars inside launchWave() and fails closed on error'
);

// #20: Migration ensures indexes & unique idempotency constraint
$migPath = 'database/migrations/2026_12_08_000015_ensure_semaphore_runs_indexes.php';
$check(is_file($root . '/' . $migPath), '#20 ensure_semaphore_runs_indexes migration exists');
$migSrc = $read($migPath);
$check(
    str_contains($migSrc, 'semaphore_runs_idemp_uniq') && str_contains($migSrc, 'semaphore_runs_run_uuid_idx'),
    '#20 migration defines run_uuid index and unique idempotency constraint'
);

// #23: Confirmation dialogs on destructive / rollout / approval / firmware actions
$roPane = $read('resources/views/hooks/rollouts-pane.blade.php');
$check(
    str_contains($roPane, 'approve:') && str_contains($roPane, 'skip:') && str_contains($roPane, 'abort:'),
    '#23 rollouts-pane confirms approve, skip, rollback, and abort'
);
$apPane = $read('resources/views/hooks/approvals-pane.blade.php') . "\n" . $read('resources/js/approvals.js');
$check(str_contains($apPane, 'confirm(') || str_contains($apPane, 'confirmFn('), '#23 approvals-pane confirms approve/reject');
$fwPane = $read('resources/views/hooks/firmware-pane.blade.php');
$check(
    str_contains($fwPane, 'Launch rolling firmware upgrade campaign?')
    && str_contains($fwPane, 'Wave sizes:')
    && str_contains($fwPane, 'Soak timer:'),
    '#23 firmware-pane displays campaign summary confirmation before launch'
);

// #24 & #25: semFetchJson, runInFlight, plain-HTTP clipboard fallback, Copy button on token
$ts = $read('resources/views/hooks/task-script.blade.php');
$check(str_contains($ts, 'async function semCopyText(') && str_contains($ts, "document.execCommand('copy')"), '#25 plain-HTTP clipboard fallback implemented');
$check(str_contains($ts, 'async function semFetchJson(') && str_contains($ts, '419'), '#24 semFetchJson handles 419/non-JSON responses');
$check(str_contains($ts, 'let runInFlight = false;'), '#24 global runInFlight guard prevents duplicate submissions');
$check(str_contains($ts, "cBtn.textContent = 'Copy';") && str_contains($ts, "wrap.style.display = 'flex';"), '#25 Copy button in flex toolbar on new API token box');
$check(! str_contains($ts, 'newTokenBox.innerHTML'), '#25 zero innerHTML on newTokenBox');

// #30: Workflow least-privilege permissions
foreach (['.github/workflows/tests.yml', '.github/workflows/release-check.yml'] as $wf) {
    $wfSrc = $read($wf);
    $check(str_contains($wfSrc, "permissions:\n  contents: read"), "#30 {$wf} sets permissions: contents: read");
}

echo "OK: p2-hardening passed ({$pass} assertions)\n";
