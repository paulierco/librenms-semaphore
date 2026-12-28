<?php

declare(strict_types=1);

$root = dirname(__DIR__);

function checkMaintPrompt(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

$controller = (string) file_get_contents($root.'/src/Http/Controllers/SemaphoreTaskController.php');
$taskScript = (string) file_get_contents($root.'/resources/views/hooks/task-script.blade.php');

checkMaintPrompt(
    str_contains($controller, 'maintenanceRequiredResponse')
        && str_contains($controller, "'error_code' => 'maintenance_required'")
        && str_contains($controller, "'maintenance_required' => true")
        && str_contains($controller, "'suggested_maintenance_minutes' => \$this->suggestedMaintenanceMinutes()")
        && substr_count($controller, 'return $this->maintenanceRequiredResponse(') >= 3,
    'Task controller returns structured maintenance_required response with suggested duration for device/group/adhoc'
);
checkMaintPrompt(
    str_contains($taskScript, 'data.maintenance_required')
        && str_contains($taskScript, 'window.confirm(promptText)')
        && str_contains($taskScript, 'Create a LibreNMS maintenance window automatically for')
        && str_contains($taskScript, 'maintenance_minutes: minutes')
        && str_contains($taskScript, 'Run stopped: no LibreNMS maintenance window was created'),
    'Run form prompts yes/no to create maintenance and retries with chosen duration or stops'
);

echo "All maintenance prompt tests passed.\n";
