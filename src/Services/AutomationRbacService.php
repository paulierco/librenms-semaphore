<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Granular Automation RBAC (3.7):
 *   Roles: noc, engineer, senior, admin
 *   Actions: view_jobs, run_diagnostics, modify_config, upgrade_firmware,
 *            reboot_core, edit_templates, approve_changes, manage_credentials, manage_users
 *   Scope restrictions: allowed_projects, allowed_groups, allowed_os, allowed_locations, max_risk
 */
class AutomationRbacService
{
    public const TABLE = 'semaphore_rbac_roles';

    public const ROLE_NOC = 'noc';
    public const ROLE_ENGINEER = 'engineer';
    public const ROLE_SENIOR = 'senior';
    public const ROLE_ADMIN = 'admin';

    public const ROLES = [
        self::ROLE_NOC,
        self::ROLE_ENGINEER,
        self::ROLE_SENIOR,
        self::ROLE_ADMIN,
    ];

    /**
     * Decision matrix: 'allow', 'approval', or 'deny'.
     */
    public const MATRIX = [
        'view_jobs' => [
            self::ROLE_NOC => 'allow',
            self::ROLE_ENGINEER => 'allow',
            self::ROLE_SENIOR => 'allow',
            self::ROLE_ADMIN => 'allow',
        ],
        'run_diagnostics' => [
            self::ROLE_NOC => 'allow',
            self::ROLE_ENGINEER => 'allow',
            self::ROLE_SENIOR => 'allow',
            self::ROLE_ADMIN => 'allow',
        ],
        'modify_config' => [
            self::ROLE_NOC => 'deny',
            self::ROLE_ENGINEER => 'allow',
            self::ROLE_SENIOR => 'allow',
            self::ROLE_ADMIN => 'allow',
        ],
        'upgrade_firmware' => [
            self::ROLE_NOC => 'deny',
            self::ROLE_ENGINEER => 'approval',
            self::ROLE_SENIOR => 'allow',
            self::ROLE_ADMIN => 'allow',
        ],
        'reboot_core' => [
            self::ROLE_NOC => 'deny',
            self::ROLE_ENGINEER => 'deny',
            self::ROLE_SENIOR => 'approval',
            self::ROLE_ADMIN => 'allow',
        ],
        'edit_templates' => [
            self::ROLE_NOC => 'deny',
            self::ROLE_ENGINEER => 'deny',
            self::ROLE_SENIOR => 'allow',
            self::ROLE_ADMIN => 'allow',
        ],
        'approve_changes' => [
            self::ROLE_NOC => 'deny',
            self::ROLE_ENGINEER => 'deny',
            self::ROLE_SENIOR => 'allow',
            self::ROLE_ADMIN => 'allow',
        ],
        'manage_credentials' => [
            self::ROLE_NOC => 'deny',
            self::ROLE_ENGINEER => 'deny',
            self::ROLE_SENIOR => 'deny',
            self::ROLE_ADMIN => 'allow',
        ],
        'manage_users' => [
            self::ROLE_NOC => 'deny',
            self::ROLE_ENGINEER => 'deny',
            self::ROLE_SENIOR => 'deny',
            self::ROLE_ADMIN => 'allow',
        ],
    ];

    private const RISK_ORDER = [
        'read_only' => 0,
        'low' => 1,
        'medium' => 2,
        'high' => 3,
        'critical' => 4,
    ];

    private static bool $tableChecked = false;

    public function ensureTable(): bool
    {
        if (self::$tableChecked) {
            return true;
        }
        try {
            if (! Schema::hasTable(self::TABLE)) {
                Schema::create(self::TABLE, static function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('user_id')->unique();
                    $table->string('username', 100)->default('');
                    $table->string('role', 24)->default('noc');
                    $table->json('scope_json')->nullable();
                    $table->timestamps();
                });
            }
            self::$tableChecked = true;

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: semaphore_rbac_roles table unavailable', ['exception' => get_class($e)]);

            return false;
        }
    }

    /** Map a template risk level to the corresponding RBAC action key. */
    public static function actionForRiskLevel(string $riskLevel): string
    {
        return match (strtolower(trim($riskLevel))) {
            'read_only' => 'run_diagnostics',
            'low', 'medium' => 'modify_config',
            'high' => 'upgrade_firmware',
            'critical' => 'reboot_core',
            default => 'modify_config',
        };
    }

    /**
     * Evaluate whether a role + optional scope restrictions allow an action.
     *
     * @param array{
     *   allowed_projects?:list<int>,
     *   allowed_os?:list<string>,
     *   allowed_locations?:list<string>,
     *   max_risk?:string
     * } $scope
     * @param array{project_id?:int,risk_level?:string,device_os?:list<string>,device_locations?:list<string>} $context
     * @return array{decision:string,reason:string} decision is 'allow', 'approval', or 'deny'
     */
    public static function evaluate(string $role, string $action, array $scope = [], array $context = []): array
    {
        $r = strtolower(trim($role));
        if (! in_array($r, self::ROLES, true)) {
            return ['decision' => 'deny', 'reason' => "Unknown automation role '{$role}'."];
        }
        $base = self::MATRIX[$action][$r] ?? 'deny';
        if ($base === 'deny') {
            return ['decision' => 'deny', 'reason' => "Automation role '{$r}' is not permitted to perform '{$action}'."];
        }

        // Scope restriction: project
        if (! empty($scope['allowed_projects']) && ! empty($context['project_id'])) {
            $allowedProj = array_map('intval', $scope['allowed_projects']);
            if (! in_array((int) $context['project_id'], $allowedProj, true)) {
                return ['decision' => 'deny', 'reason' => "Role scope does not include Semaphore project #{$context['project_id']}."];
            }
        }

        // Scope restriction: max_risk
        if (! empty($scope['max_risk']) && ! empty($context['risk_level'])) {
            $maxRank = self::RISK_ORDER[strtolower((string) $scope['max_risk'])] ?? 4;
            $reqRank = self::RISK_ORDER[strtolower((string) $context['risk_level'])] ?? 1;
            if ($reqRank > $maxRank) {
                return ['decision' => 'deny', 'reason' => "Template risk '{$context['risk_level']}' exceeds your role maximum risk '{$scope['max_risk']}'."];
            }
        }

        // Scope restriction: OS
        if (! empty($scope['allowed_os']) && ! empty($context['device_os'])) {
            $allowedOs = array_map('strtolower', $scope['allowed_os']);
            foreach ($context['device_os'] as $os) {
                if ($os !== '' && ! in_array(strtolower($os), $allowedOs, true)) {
                    return ['decision' => 'deny', 'reason' => "Device OS '{$os}' is outside your role OS scope."];
                }
            }
        }

        // Scope restriction: Site / Location
        if (! empty($scope['allowed_locations']) && ! empty($context['device_locations'])) {
            $allowedLocs = array_map('strtolower', $scope['allowed_locations']);
            foreach ($context['device_locations'] as $loc) {
                if ($loc !== '' && ! in_array(strtolower($loc), $allowedLocs, true)) {
                    return ['decision' => 'deny', 'reason' => "Site '{$loc}' is outside your role location scope."];
                }
            }
        }

        return [
            'decision' => $base,
            'reason' => $base === 'approval' ? "Role '{$r}' requires change approval for '{$action}'." : 'Allowed',
        ];
    }

    /** @return ?array{user_id:int,username:string,role:string,scope:array<string,mixed>} */
    public function findForUser(int $userId): ?array
    {
        if ($userId <= 0 || ! $this->ensureTable()) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('user_id', $userId)->first();

        return $row !== null ? $this->hydrate($row) : null;
    }

    /** @return list<array{user_id:int,username:string,role:string,scope:array<string,mixed>}> */
    public function all(): array
    {
        if (! $this->ensureTable()) {
            return [];
        }
        $out = [];
        foreach (DB::table(self::TABLE)->orderBy('username')->get() as $row) {
            $out[] = $this->hydrate($row);
        }

        return $out;
    }

    /** @param array<string,mixed> $scope */
    public function assignRole(int $userId, string $username, string $role, array $scope = []): array
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('User ID must be a positive integer.');
        }
        $r = strtolower(trim($role));
        if (! in_array($r, self::ROLES, true)) {
            throw new InvalidArgumentException('Role must be one of: noc, engineer, senior, admin.');
        }
        if (! $this->ensureTable()) {
            throw new \RuntimeException('RBAC roles table is unavailable.');
        }

        $now = now();
        $payload = [
            'username' => substr(trim($username), 0, 100),
            'role' => $r,
            'scope_json' => json_encode($scope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'updated_at' => $now,
        ];
        if (DB::table(self::TABLE)->where('user_id', $userId)->exists()) {
            DB::table(self::TABLE)->where('user_id', $userId)->update($payload);
        } else {
            $payload['user_id'] = $userId;
            $payload['created_at'] = $now;
            DB::table(self::TABLE)->insert($payload);
        }

        return $this->findForUser($userId) ?? ['user_id' => $userId, 'username' => $username, 'role' => $r, 'scope' => $scope];
    }

    public function removeRole(int $userId): bool
    {
        if ($userId <= 0 || ! $this->ensureTable()) {
            return false;
        }

        return DB::table(self::TABLE)->where('user_id', $userId)->delete() > 0;
    }

    /** @return array{user_id:int,username:string,role:string,scope:array<string,mixed>} */
    private function hydrate(object $row): array
    {
        $scope = is_string($row->scope_json ?? null) ? json_decode($row->scope_json, true) : [];

        return [
            'user_id' => (int) ($row->user_id ?? 0),
            'username' => (string) ($row->username ?? ''),
            'role' => (string) ($row->role ?? self::ROLE_NOC),
            'scope' => is_array($scope) ? $scope : [],
        ];
    }
}
