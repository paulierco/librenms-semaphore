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

echo "All client and policy tests passed.\n";
