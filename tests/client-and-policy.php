<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SemaphoreClient.php';
require_once __DIR__.'/../src/Services/SemaphorePolicy.php';

use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;

$GLOBALS['sem_cfg'] = [
    'semaphore.allowed_templates' => '',
    'semaphore.confirm_keywords' => 'upgrade,firmware,reboot,reload,reset,wipe,factory',
    'semaphore.max_group_hosts' => 50,
    'semaphore.target_field' => 'hostname',
];

function config(string $key, mixed $default = null): mixed
{
    return $GLOBALS['sem_cfg'][$key] ?? $default;
}

function check(bool $ok, string $label): void
{
    if (! $ok) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. URL validation.
check(SemaphoreClient::validatedBaseUrl('https://semaphore.example.net/') === 'https://semaphore.example.net',
    'HTTPS URL accepted and normalized');
check(SemaphoreClient::validatedBaseUrl('http://127.0.0.1:3000', true) === 'http://127.0.0.1:3000',
    'HTTP URL accepted when allow_http is enabled');

foreach ([
    '',
    'http://semaphore.example.net',
    'ftp://semaphore.example.net',
    'https://user:pass@semaphore.example.net',
    'https://semaphore.example.net?foo=1',
] as $badUrl) {
    try {
        SemaphoreClient::validatedBaseUrl($badUrl, false);
        check(false, "should reject bad URL: {$badUrl}");
    } catch (InvalidArgumentException) {
        check(true, "rejected invalid URL: {$badUrl}");
    }
}

// 2. Template allowlist & confirmation keywords.
check(SemaphorePolicy::isTemplateAllowed(5, '') === true, 'empty allowlist permits all positive template IDs');
check(SemaphorePolicy::isTemplateAllowed(0, '') === false, 'template ID 0 rejected');
check(SemaphorePolicy::isTemplateAllowed(4, '1, 4, 9') === true && SemaphorePolicy::isTemplateAllowed(2, '1, 4, 9') === false,
    'explicit template allowlist enforced');

check(SemaphorePolicy::requiresTypedConfirmation('Upgrade MikroTik RouterOS') === true
    && SemaphorePolicy::requiresTypedConfirmation('Switch Firmware Rollout') === true
    && SemaphorePolicy::requiresTypedConfirmation('Backup Switch Config') === false,
    'confirmation keywords flag upgrade/firmware playbooks only');

// 3. Target host & limit safety.
check(SemaphorePolicy::buildLimit(['sw1.example.net', 'sw2.example.net', 'sw1.example.net']) === 'sw1.example.net,sw2.example.net',
    'buildLimit deduplicates and joins valid hosts');

foreach (['', '-e', '--extra-vars', 'sw1;rm -rf /', 'sw1 sw2', 'sw1,sw2', 'sw*'] as $badHost) {
    try {
        SemaphorePolicy::validateTargetHost($badHost);
        check(false, "should reject bad host: {$badHost}");
    } catch (InvalidArgumentException) {
        check(true, "rejected unsafe target host: {$badHost}");
    }
}

try {
    SemaphorePolicy::buildLimit(['sw1', 'sw2', 'sw3'], 2);
    check(false, 'should reject exceeding max_group_hosts');
} catch (InvalidArgumentException) {
    check(true, 'enforces max_group_hosts cap');
}

// 4. Device target resolution (hostname vs binary/string IP).
$dev = (object) ['hostname' => 'core-sw1.lan', 'ip' => inet_pton('192.0.2.10')];
check(SemaphorePolicy::deviceTarget($dev, 'hostname') === 'core-sw1.lan', 'deviceTarget returns hostname');
check(SemaphorePolicy::deviceTarget($dev, 'ip') === '192.0.2.10', 'deviceTarget decodes binary IP');

// 5. Message sanitization & ANSI stripping.
check(SemaphorePolicy::sanitizeMessage('admin', "Line1\nLine2", 'device sw1') === '[LibreNMS:admin] device sw1 — Line1 Line2',
    'sanitizeMessage prefixes user and strips control characters');
check(SemaphorePolicy::stripAnsi("\x1B[32mok: [sw1]\x1B[0m") === 'ok: [sw1]',
    'stripAnsi removes ANSI color escape sequences');
check(SemaphorePolicy::ansibleGroupSlug('Bocsig Core Switches!') === 'bocsig_core_switches',
    'ansibleGroupSlug produces safe Ansible group identifier');

// 6. v0.2.0 multi-project, tags, branch, survey vars, and OS matching.
check(SemaphorePolicy::configuredProjectIds('1, 2, 5') === [1, 2, 5]
    && SemaphorePolicy::isProjectAllowed(2, '1,2,5') === true
    && SemaphorePolicy::isProjectAllowed(9, '1,2,5') === false
    && SemaphorePolicy::isAutoProjects('auto') === true
    && SemaphorePolicy::isProjectAllowed(99, 'auto') === true,
    'multi-project and auto project allowlist rules enforced');

check(SemaphorePolicy::validateTags('backup, ntp, backup') === 'backup,ntp',
    'validateTags normalizes and deduplicates valid tags');
try {
    SemaphorePolicy::validateTags('ok;rm -rf /');
    check(false, 'should reject unsafe Ansible tag');
} catch (InvalidArgumentException) {
    check(true, 'rejected unsafe Ansible tag');
}

check(SemaphorePolicy::validateGitBranch('release/v2.1') === 'release/v2.1',
    'validateGitBranch accepts valid branch names');
try {
    SemaphorePolicy::validateGitBranch('../evil');
    check(false, 'should reject unsafe Git branch');
} catch (InvalidArgumentException) {
    check(true, 'rejected unsafe Git branch');
}

$surveyDefs = [
    ['name' => 'version', 'title' => 'Target Version', 'type' => 'enum', 'required' => true, 'values' => [['name' => '7.16', 'value' => '7.16'], ['name' => '7.17', 'value' => '7.17']]],
    ['name' => 'vlan', 'title' => 'VLAN ID', 'type' => 'int', 'required' => false, 'values' => []],
];
$cleanSurvey = SemaphorePolicy::validateSurveyVars($surveyDefs, ['version' => '7.17', 'vlan' => '100', 'injected' => 'evil']);
check($cleanSurvey === ['version' => '7.17', 'vlan' => 100],
    'validateSurveyVars validates enum/int and drops unknown keys');

try {
    SemaphorePolicy::validateSurveyVars($surveyDefs, ['version' => '9.99']);
    check(false, 'should reject invalid enum value');
} catch (InvalidArgumentException) {
    check(true, 'rejected invalid survey enum value');
}

check(SemaphorePolicy::templateMatchesOs(['name' => 'Upgrade MikroTik RouterOS', 'description' => '', 'playbook' => 'ros.yml'], 'routeros') === true
    && SemaphorePolicy::templateMatchesOs(['name' => 'Backup Cisco IOS', 'description' => '', 'playbook' => 'ios.yml'], 'routeros') === false,
    'templateMatchesOs matches vendor/OS aliases accurately');

// 7. v0.3.0 maintenance minutes, cron validation, and schedule name.
check(SemaphorePolicy::validateMaintenanceMinutes('30') === 30
    && SemaphorePolicy::validateMaintenanceMinutes('999') === 0
    && SemaphorePolicy::validateMaintenanceMinutes(0) === 0,
    'validateMaintenanceMinutes allows only bounded presets');

check(SemaphorePolicy::validateCron('0 2 * * *') === '0 2 * * *'
    && SemaphorePolicy::validateCron('0 */6 1-15 * 0,6') === '0 */6 1-15 * 0,6',
    'validateCron accepts standard 5-field cron expressions');

foreach (['0 2 * *', '0 2 * * * ; rm -rf /', 'every day'] as $badCron) {
    try {
        SemaphorePolicy::validateCron($badCron);
        check(false, "should reject invalid cron: {$badCron}");
    } catch (InvalidArgumentException) {
        check(true, "rejected invalid cron: {$badCron}");
    }
}

check(SemaphorePolicy::validateScheduleName("Nightly\nBackup") === 'Nightly Backup',
    'validateScheduleName strips control chars');

// 8. v0.5.0 human-readable cron & next-run preview.
$cronDaily = SemaphorePolicy::describeCron('0 2 * * *', strtotime('2026-12-05T00:30:00Z'));
check($cronDaily['summary'] === 'Daily at 02:00 UTC'
    && $cronDaily['nextRun'] === '2026-12-05 02:00 UTC'
    && $cronDaily['nextIn'] === 'in 1h 30m',
    'describeCron formats daily summary and exact next UTC run');

$cronWeekly = SemaphorePolicy::describeCron('30 3 * * 0', strtotime('2026-12-05T00:00:00Z'));
check($cronWeekly['summary'] === 'Weekly on Sun at 03:30 UTC'
    && $cronWeekly['nextRun'] === '2026-12-06 03:30 UTC',
    'describeCron formats weekly Sunday summary and next UTC run');

echo "All client and policy tests passed.\n";
