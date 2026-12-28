<?php

declare(strict_types=1);

/**
 * Contract & hygiene tests for P3 (v0.35.0):
 * #21 Live log cache size cap & 2s active coalesce TTL
 * #26 Device-tab dark-mode error pill & .sem-members-box styles
 * #27 Project info tab restricted to $canManage on device tab
 * #28 ARIA attributes on tablist, tabs, refresh button, search input & survey labels
 * #32 SECURITY.md, CONTRIBUTING.md, and Permission Matrix in README.md
 */

$root = dirname(__DIR__);
$read = static fn (string $rel): string => (string) file_get_contents($root . '/' . $rel);

$pass = 0;
$check = static function (bool $cond, string $label) use (&$pass): void {
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
};

// #21
$taskSvc = $read('src/Services/TaskService.php');
$check(
    str_contains($taskSvc, '$maxCachedLines = max($cap * 2, 10000);')
    && preg_match('/Cache::put\(\$cacheKey,\s*\[\s*\'task\' => \$task,\s*\'rawOutput\' => \$cacheLines,\s*\'terminal\' => \$terminal,\s*\], 2\);/s', $taskSvc) === 1,
    '#21 TaskService caps cached live log output lines and uses short 2s cache TTL'
);

// #26, #27, #28 on device tab
$devTab = $read('resources/views/device/tabs/semaphore.blade.php');
$sharedStyles = $read('resources/views/hooks/styles.blade.php');
$check(str_contains($sharedStyles, '.dark .sem-pill-err'), '#26 shared plugin stylesheet (used by the device tab) defines .dark .sem-pill-err');
$check(str_contains($sharedStyles, '.sem-members-box {') && str_contains($devTab, "@include('semaphore::hooks.styles')"), '#26 device tab includes the shared stylesheet defining .sem-members-box');
$check(str_contains($devTab, 'aria-label="Automation history sections"'), '#28 tablist has aria-label');
$check(str_contains($devTab, 'aria-controls="sem-pane-device"'), '#28 tabs have aria-controls');
$check(str_contains($devTab, 'aria-label="Refresh job history"'), '#28 refresh icon button has aria-label');
$check(str_contains($devTab, 'aria-label="Filter jobs"'), '#28 history search input has aria-label');

// #27: Project info button inside @if($canManage)
$managePos = strpos($devTab, '@if($canManage)');
$projInfoPos = strpos($devTab, 'data-sem-history-tab="project-info"');
$check($managePos !== false && $projInfoPos !== false && $projInfoPos > $managePos, '#27 Project info tab is gated behind @if($canManage)');

// #28: Survey labels linked with for/id
$ts = $read('resources/views/hooks/task-script.blade.php');
$check(str_contains($ts, "label.setAttribute('for', fieldId);") && str_contains($ts, 'input.id = fieldId;'), '#28 survey labels are linked to inputs via for/id');

// #32: Governance files & README permission matrix
$check(is_file($root . '/SECURITY.md'), '#32 SECURITY.md exists');
$check(is_file($root . '/CONTRIBUTING.md'), '#32 CONTRIBUTING.md exists');
$readme = $read('README.md');
$check(str_contains($readme, '## Who can do what') && str_contains($readme, '`plugin.admin`'), '#32 README documents the permission matrix (Who can do what)');

echo "OK: p3-hardening passed ({$pass} assertions)\n";
