<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SemaphorePolicy.php';
require_once __DIR__.'/../src/Services/TemplatePolicyService.php';

use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyService;

$GLOBALS['tp_cfg'] = [
    'semaphore.confirm_keywords' => 'upgrade,firmware,reboot',
    'semaphore.safe_dry_run_templates' => '',
];

function config(string $key, mixed $default = null): mixed
{
    return $GLOBALS['tp_cfg'][$key] ?? $default;
}

function assertTp(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 3.9 Explicit risk classification overrides keyword heuristics
$readOnlyPol = TemplatePolicyService::resolveEffectivePolicy(10, 'Show firmware version', [
    'risk_level' => 'read_only',
    'supported_os' => [],
    'supported_models' => [],
    'require_maintenance' => false,
]);
assertTp($readOnlyPol['policy_source'] === 'explicit'
    && $readOnlyPol['risk_level'] === 'read_only'
    && $readOnlyPol['requires_confirm'] === false
    && $readOnlyPol['safe_dry_run'] === true,
    '3.9 explicit read_only policy overrides firmware keyword heuristic and permits dry-run bypass');

$mediumPol = TemplatePolicyService::resolveEffectivePolicy(11, 'Add VLAN', [
    'risk_level' => 'medium',
    'supported_os' => ['iosxe', 'aos8'],
    'supported_models' => [],
    'require_maintenance' => false,
]);
assertTp($mediumPol['requires_confirm'] === true && $mediumPol['risk_label'] === 'Medium',
    '3.9 explicit medium policy requires confirmation even without disruptive keywords');

// 3.10 YAML policy parser matches the 3.10 specification format
$yaml = <<<'YAML'
template_id: 42
risk: high
supported_os:
  - aos7
  - aos8
supported_models:
  - OS6860
  - OS6860N
  - OS6900
requirements:
  maintenance: true
  backup: true
  approval: true
max_parallel_hosts: 5
YAML;

$parsed = TemplatePolicyService::parseYamlOrJson($yaml);
assertTp($parsed['template_id'] === 42
    && $parsed['risk_level'] === 'high'
    && $parsed['supported_os'] === ['aos7', 'aos8']
    && $parsed['supported_models'] === ['OS6860', 'OS6860N', 'OS6900']
    && $parsed['require_maintenance'] === true
    && $parsed['require_backup'] === true
    && $parsed['require_approval'] === true
    && $parsed['max_parallel_hosts'] === 5,
    '3.10 YAML parser parses template_id, risk, supported_os, supported_models, requirements, and max_parallel_hosts');

$resolved42 = TemplatePolicyService::resolveEffectivePolicy(42, 'AOS8 Config', $parsed);

// 3.10 Strict OS & model compatibility enforcement: AOS8 playbook MUST block AOS6 switch
$compatBad = TemplatePolicyService::checkCompatibility($resolved42, [
    ['device_id' => 1, 'hostname' => 'sw-aos8-01', 'os' => 'aos8', 'hardware' => 'OS6860N-P48Z'],
    ['device_id' => 2, 'hostname' => 'sw-aos6-01', 'os' => 'aos6', 'hardware' => 'OS6450-P24'],
]);
assertTp($compatBad['compatible'] === false
    && count($compatBad['incompatible']) === 1
    && $compatBad['incompatible'][0]['hostname'] === 'sw-aos6-01',
    '3.10 compatibility check blocks AOS6 switch when template only supports aos7/aos8 and OS6860/OS6900');

// 3.10 Compatible devices pass (including prefix match OS6860N-P48Z -> OS6860N)
$compatGood = TemplatePolicyService::checkCompatibility($resolved42, [
    ['device_id' => 1, 'hostname' => 'sw-aos8-01', 'os' => 'aos8', 'hardware' => 'OS6860N-P48Z'],
    ['device_id' => 3, 'hostname' => 'sw-aos7-02', 'os' => 'aos7', 'hardware' => 'OS6900-X72'],
]);
assertTp($compatGood['compatible'] === true && $compatGood['incompatible'] === [],
    '3.10 compatibility check passes matching aos7/aos8 OS and OS6860N/OS6900 hardware');

// 3.10 max_parallel_hosts enforcement
$sixSwitches = [];
for ($i = 1; $i <= 6; $i++) {
    $sixSwitches[] = ['device_id' => $i, 'hostname' => "sw{$i}", 'os' => 'aos8', 'hardware' => 'OS6860'];
}
$compatTooMany = TemplatePolicyService::checkCompatibility($resolved42, $sixSwitches);
assertTp($compatTooMany['compatible'] === false && $compatTooMany['exceedsMaxParallel'] === true && $compatTooMany['maxParallelHosts'] === 5,
    '3.10 compatibility check blocks batch exceeding template max_parallel_hosts=5');

echo "All v0.17.0 template risk & compatibility tests passed.\n";
