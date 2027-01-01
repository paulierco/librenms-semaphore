<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\DTO;

/**
 * Input context for centralized template-policy enforcement in PolicyGuard.
 */
final class PolicyContext
{
    public const OP_RUN = 'run';
    public const OP_RETRY = 'retry';
    public const OP_ROLLOUT_WAVE = 'rollout_wave';
    public const OP_ROLLBACK = 'rollback';
    public const OP_SCHEDULE = 'schedule';
    public const OP_PORT_ACTION = 'port_action';

    /**
     * @param array<string,mixed> $policy Resolved policy from TemplatePolicyService::resolveEffectivePolicy()
     * @param list<object|array<string,mixed>> $devices Device models or normalized arrays
     * @param array<string,mixed> $survey
     */
    public function __construct(
        public readonly int $templateId,
        public readonly string $templateName,
        public readonly array $policy,
        public readonly array $devices,
        public readonly string $operation = self::OP_RUN,
        public readonly bool $dryRun = false,
        public readonly int $maintenanceMinutes = 0,
        public readonly ?string $confirmText = null,
        public readonly ?string $confirmExpected = null,
        public readonly ?object $user = null,
        public readonly array $survey = [],
        public readonly bool $excludeInMaintenance = false,
        public readonly ?string $confirmedBy = null,
        public readonly ?string $confirmedAt = null,
        public readonly ?int $largestWaveSize = null,
        public readonly bool $requireConfirmation = true,
        public readonly bool $enforceMaintenance = true,
        public readonly ?bool $globalRequireMaintenance = null,
        public readonly bool $skipMaintenanceIfNoState = false,
    ) {}
}
