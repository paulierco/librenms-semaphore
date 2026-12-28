<?php

declare(strict_types=1);

$root = dirname(__DIR__);

function checkPolicyLabels(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

$tabSrc = (string) file_get_contents($root.'/src/Tabs/SemaphoreTab.php');
$tabBlade = (string) file_get_contents($root.'/resources/views/device/tabs/semaphore.blade.php');
$settingsSrc = (string) file_get_contents($root.'/src/Services/SettingsService.php');
$settingsBlade = (string) file_get_contents($root.'/resources/views/hooks/settings-panel.blade.php');
$taskScript = (string) file_get_contents($root.'/resources/views/hooks/task-script.blade.php');

checkPolicyLabels(
    str_contains($tabSrc, 'checkCompatibility($pol, $compatDevice)')
        && str_contains($tabSrc, "\$templates[\$idx]['compatible']")
        && str_contains($tabSrc, "\$templates[\$idx]['compatibilityReasons']"),
    'SemaphoreTab annotates each template with per-device policy compatibility'
);
checkPolicyLabels(
    str_contains($tabBlade, '$compatibleTemplates = array_values(array_filter(')
        && str_contains($tabBlade, '@foreach($compatibleTemplates as $tpl)')
        && str_contains($tabBlade, 'No compatible Semaphore templates for this device'),
    'Device Automation tab only renders policy-compatible templates'
);
checkPolicyLabels(
    str_contains($settingsSrc, 'function templateMetadataForPolicies')
        && str_contains($settingsSrc, "'templatePolicyMeta'")
        && str_contains($settingsSrc, 'templateMetadataForPolicies($templatePolicies)')
        && str_contains($settingsSrc, 'project/{$projectId}/templates'),
    'SettingsService resolves Semaphore template names/playbooks for policy rows'
);
checkPolicyLabels(
    str_contains($settingsSrc, 'function availableTemplates')
        && str_contains($settingsSrc, "'availableTemplates' => \$this->availableTemplates()"),
    'SettingsService loads selectable Semaphore templates for the policy form'
);
checkPolicyLabels(
    str_contains($settingsBlade, '$policyMeta = is_array($templatePolicyMeta ?? null)')
        && str_contains($settingsBlade, "\$polMeta['name']")
        && str_contains($settingsBlade, "\$polMeta['playbook']"),
    'Template Policies settings table displays template name and playbook next to ID'
);
checkPolicyLabels(
    str_contains($settingsBlade, 'data-sem-pol-template-select')
        && str_contains($settingsBlade, 'Project #{{ $ptpl[\'project_id\'] }} · #{{ $ptpl[\'id\'] }}')
        && str_contains($settingsBlade, 'syncPolicyTemplateSelection'),
    'Template policy form provides a Semaphore template selector with project/ID/name/playbook'
);
checkPolicyLabels(
    str_contains($taskScript, "wrap.style.flex = '1 1 320px'")
        && str_contains($taskScript, "input.style.width = '100%'")
        && str_contains($taskScript, "help.className = 'sem-sub'")
        && str_contains($taskScript, 'help.textContent = sv.description'),
    'Survey inputs are wide and show visible description/example help text'
);

echo "All policy template label and selector tests passed.\n";
