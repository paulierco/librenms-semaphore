<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use InvalidArgumentException;

/**
 * Selectable Operational Safety Profiles:
 * Standardizes production safety defaults so administrators can select a single
 * profile via SEMAPHORE_PROFILE (or UI settings) instead of manually tuning dozens
 * of individual flags.
 */
final class OperationalProfileService
{
    public const PROFILE_CUSTOM = 'custom';
    public const PROFILE_DEVELOPMENT = 'development';
    public const PROFILE_READ_ONLY = 'read_only_diagnostics';
    public const PROFILE_STANDARD_PROD = 'standard_production';
    public const PROFILE_CRITICAL_INFRA = 'critical_infrastructure';
    public const PROFILE_OT_PROD = 'ot_production';

    /**
     * Catalog of all supported operational profiles and their baseline config presets.
     *
     * @return array<string,array{label:string,usage:string,settings:array<string,mixed>}>
     */
    public static function catalog(): array
    {
        return [
            self::PROFILE_CUSTOM => [
                'label' => 'Custom',
                'usage' => 'Manual per-variable configuration',
                'settings' => [],
            ],
            self::PROFILE_DEVELOPMENT => [
                'label' => 'Development',
                'usage' => 'Testing and experimentation',
                'settings' => [
                    'read_only_mode' => false,
                    'preflight_enforce' => false,
                    'preflight_ssh' => false,
                    'require_maintenance' => false,
                    'rbac_enabled' => false,
                    'servicenow_require_ticket' => false,
                    'allow_disruptive_schedules' => false,
                    'redact_logs' => true,
                    'oxidized_auto_backup' => false,
                ],
            ],
            self::PROFILE_READ_ONLY => [
                'label' => 'Read-only diagnostics',
                'usage' => 'Inventory and information gathering',
                'settings' => [
                    'read_only_mode' => true,
                    'manage_project' => false,
                    'manage_users' => false,
                    'preflight_enforce' => false,
                    'allow_disruptive_schedules' => false,
                    'redact_logs' => true,
                ],
            ],
            self::PROFILE_STANDARD_PROD => [
                'label' => 'Standard production',
                'usage' => 'Mandatory health validation',
                'settings' => [
                    'read_only_mode' => false,
                    'preflight_enforce' => true,
                    'require_maintenance' => true,
                    'allow_disruptive_schedules' => false,
                    'redact_logs' => true,
                    'oxidized_auto_backup' => true,
                    'background_rollouts' => true,
                ],
            ],
            self::PROFILE_CRITICAL_INFRA => [
                'label' => 'Critical infrastructure',
                'usage' => 'Mandatory approval and stricter validation',
                'settings' => [
                    'read_only_mode' => false,
                    'preflight_enforce' => true,
                    'preflight_ssh' => true,
                    'require_maintenance' => true,
                    'rbac_enabled' => true,
                    'servicenow_require_ticket' => true,
                    'allow_team_task_control' => false,
                    'allow_disruptive_schedules' => false,
                    'redact_logs' => true,
                    'oxidized_auto_backup' => true,
                    'background_rollouts' => true,
                ],
            ],
            self::PROFILE_OT_PROD => [
                'label' => 'OT production',
                'usage' => 'Site-specific maintenance and approval requirements',
                'settings' => [
                    'read_only_mode' => false,
                    'preflight_enforce' => true,
                    'preflight_ssh' => true,
                    'require_maintenance' => true,
                    'exclude_in_maintenance' => true,
                    'auto_maintenance_minutes' => 30,
                    'rbac_enabled' => true,
                    'servicenow_require_ticket' => true,
                    'allow_team_task_control' => false,
                    'allow_disruptive_schedules' => false,
                    'redact_logs' => true,
                    'oxidized_auto_backup' => true,
                    'oxidized_max_age_hours' => 12,
                    'preflight_max_poll_age_minutes' => 10,
                    'max_group_hosts' => 25,
                    'background_rollouts' => true,
                ],
            ],
        ];
    }

    /**
     * Resolve the normalized profile name and its settings map.
     *
     * @return array<string,mixed>
     */
    public static function settingsForProfile(string $profile): array
    {
        $key = strtolower(trim($profile));
        if ($key === '') {
            return [];
        }
        $catalog = self::catalog();
        if (! isset($catalog[$key])) {
            throw new InvalidArgumentException("Unknown operational profile '{$profile}'. Allowed: ".implode(', ', array_keys($catalog)).'.');
        }

        return $catalog[$key]['settings'];
    }

    /**
     * Apply a named operational profile on top of base config values (leaving any explicit
     * user overrides intact when provided).
     *
     * @param array<string,mixed> $baseConfig
     * @param array<string,mixed> $explicitOverrides
     * @return array<string,mixed>
     */
    public static function applyProfile(string $profile, array $baseConfig, array $explicitOverrides = []): array
    {
        $preset = self::settingsForProfile($profile);
        $merged = array_merge($baseConfig, $preset);
        foreach ($explicitOverrides as $k => $v) {
            if ($v !== null) {
                $merged[$k] = $v;
            }
        }

        return $merged;
    }
}
