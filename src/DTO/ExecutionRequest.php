<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\DTO;

/**
 * Typed immutable DTO replacing long positional parameter lists when orchestrating
 * single-device, group, and ad-hoc Semaphore automation executions.
 */
final class ExecutionRequest
{
    /**
     * @param array<string,mixed> $template
     * @param list<string> $targets
     * @param list<int> $allDeviceIds
     * @param list<int> $uncoveredIds
     * @param array<string,mixed> $survey
     * @param ?list<object|array<string,mixed>> $targetDevices Pre-loaded device metadata for PolicyGuard
     */
    public function __construct(
        public readonly int $projectId,
        public readonly array $template,
        public readonly array $targets,
        public readonly array $allDeviceIds,
        public readonly array $uncoveredIds,
        public readonly int $maintenanceMinutes,
        public readonly int $userId,
        public readonly string $username,
        public readonly bool $dryRun = false,
        public readonly bool $debug = false,
        public readonly ?string $note = null,
        public readonly string $scopeLabel = '',
        public readonly bool $diff = false,
        public readonly ?string $tags = null,
        public readonly ?string $skipTags = null,
        public readonly ?string $gitBranch = null,
        public readonly array $survey = [],
        public readonly ?object $auditDevice = null,
        public readonly ?int $instanceId = null,
        public readonly ?string $changeTicket = null,
        public readonly ?int $approvalId = null,
        public readonly string $approvalState = 'not_required',
        public readonly ?string $idempotencyKey = null,
        public readonly ?int $rolloutId = null,
        public readonly ?string $rolloutPlanHash = null,
        public readonly string $operation = 'run',
        public readonly ?string $confirmText = null,
        public readonly ?string $confirmExpected = null,
        public readonly ?string $confirmedBy = null,
        public readonly ?string $confirmedAt = null,
        public readonly ?array $targetDevices = null,
    ) {}
}
