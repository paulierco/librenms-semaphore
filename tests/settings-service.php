<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SemaphoreClient.php';
require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/NotificationService.php';
require_once __DIR__.'/../src/Services/SettingsService.php';

use LibreNMS\Plugins\Semaphore\Services\SettingsService;

function config(string $key, mixed $default = null): mixed
{
    return $default;
}

function assertSet(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

$fakeEncrypt = static fn (string $plain): string => 'ENC:'.base64_encode($plain);
$fakeDecrypt = static fn (string $cipher): string => str_starts_with($cipher, 'ENC:') ? (string) base64_decode(substr($cipher, 4)) : '';

// 1. normalizeForSave validates URL, clamps numbers, encrypts token, and never stores plaintext token.
$saved = SettingsService::normalizeForSave([
    'url' => 'https://semaphore.example.net/',
    'token' => 'secret-bearer-token',
    'project_id' => '1, 2, 1',
    'allow_http' => false,
    'timeout_seconds' => 99,
    'template_cache_seconds' => -5,
    'max_group_hosts' => 500,
    'device_tab' => '1',
    'overview_panel' => '1',
    'allowed_templates' => '4, 7',
    'confirm_keywords' => 'upgrade,reboot',
    'show_direct_link' => '1',
    'inventory_enabled' => '1',
    'target_field' => 'ip',
    'manage_project' => '1',
    'manage_users' => '',
], [], $fakeEncrypt);

assertSet($saved['url'] === 'https://semaphore.example.net'
    && $saved['project_id'] === '1,2'
    && $saved['timeout_seconds'] === 30
    && $saved['template_cache_seconds'] === 0
    && $saved['max_group_hosts'] === 200
    && $saved['allowed_templates'] === '4,7'
    && $saved['target_field'] === 'ip'
    && $saved['manage_users'] === false
    && ! array_key_exists('token', $saved)
    && str_starts_with((string) ($saved['token_encrypted'] ?? ''), 'ENC:'),
    'normalizeForSave validates inputs, clamps bounds, and encrypts API token');

// 2. Blank token preserves previously saved encrypted token; clear_token removes it.
$kept = SettingsService::normalizeForSave([
    'url' => 'https://semaphore.example.net',
    'token' => '',
    'project_id' => 'auto',
], $saved, $fakeEncrypt);
assertSet(($kept['token_encrypted'] ?? '') === $saved['token_encrypted'] && $kept['project_id'] === 'auto',
    'normalizeForSave preserves existing encrypted token when blank and accepts project_id=auto');

$cleared = SettingsService::normalizeForSave([
    'url' => 'https://semaphore.example.net',
    'token' => '',
    'clear_token' => '1',
    'project_id' => '1',
], $saved, $fakeEncrypt);
assertSet(! array_key_exists('token_encrypted', $cleared),
    'normalizeForSave clears stored encrypted token when clear_token=1');

// 3. Invalid HTTP URL rejected unless allow_http is enabled.
try {
    SettingsService::normalizeForSave(['url' => 'http://semaphore.local', 'allow_http' => false], [], $fakeEncrypt);
    assertSet(false, 'HTTP URL without allow_http must be rejected');
} catch (InvalidArgumentException) {
    assertSet(true, 'rejected HTTP URL when allow_http is disabled');
}

// 4. resolveEffectiveConfig merges DB overrides over .env defaults and decrypts token.
$envDefaults = [
    'url' => 'https://env.example.net',
    'token' => 'env-token',
    'project_id' => '1',
    'allow_http' => false,
    'timeout_seconds' => 10,
    'template_cache_seconds' => 60,
    'device_tab' => true,
    'overview_panel' => false,
    'allowed_templates' => '',
    'confirm_keywords' => 'upgrade',
    'max_group_hosts' => 50,
    'show_direct_link' => true,
    'inventory_enabled' => false,
    'target_field' => 'hostname',
    'manage_project' => true,
    'manage_users' => true,
];
$effective = SettingsService::resolveEffectiveConfig($saved, $envDefaults, $fakeDecrypt);
assertSet($effective['url'] === 'https://semaphore.example.net'
    && $effective['token'] === 'secret-bearer-token'
    && $effective['overview_panel'] === true
    && $effective['manage_users'] === false,
    'resolveEffectiveConfig overlays DB settings and decrypts API token over .env defaults');

// 5. Fallback to .env token when DB token is cleared.
$fallback = SettingsService::resolveEffectiveConfig($cleared, $envDefaults, $fakeDecrypt);
assertSet($fallback['token'] === 'env-token',
    'resolveEffectiveConfig falls back to .env token when DB token is absent');

echo "All SettingsService v0.10.0 tests passed.\n";
