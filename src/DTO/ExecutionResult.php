<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\DTO;

/**
 * Typed immutable result DTO for ExecutionOrchestrator so internal callers
 * (such as RolloutService) do not need to parse HTTP JsonResponse payloads.
 */
final class ExecutionResult
{
    /**
     * @param ?array<string,mixed> $task
     * @param ?array<string,mixed> $preflight
     */
    public function __construct(
        public readonly bool $ok,
        public readonly ?array $task = null,
        public readonly ?int $maintId = null,
        public readonly ?string $runUuid = null,
        public readonly bool $idempotentReplay = false,
        public readonly ?string $error = null,
        public readonly int $statusCode = 200,
        public readonly bool $ambiguous = false,
        public readonly ?array $preflight = null,
    ) {}

    /** @param array<string,mixed> $task */
    public static function success(
        array $task,
        ?int $maintId = null,
        ?string $runUuid = null,
        bool $idempotentReplay = false,
    ): self {
        return new self(
            ok: true,
            task: $task,
            maintId: $maintId,
            runUuid: $runUuid,
            idempotentReplay: $idempotentReplay,
            statusCode: 200,
        );
    }

    /** @param ?array<string,mixed> $preflight */
    public static function failure(
        string $error,
        int $statusCode = 422,
        bool $ambiguous = false,
        ?array $preflight = null,
    ): self {
        return new self(
            ok: false,
            error: $error,
            statusCode: $statusCode,
            ambiguous: $ambiguous,
            preflight: $preflight,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'task' => $this->task,
            'maintId' => $this->maintId,
            'runUuid' => $this->runUuid,
            'idempotentReplay' => $this->idempotentReplay,
            'error' => $this->error,
            'statusCode' => $this->statusCode,
            'ambiguous' => $this->ambiguous,
            'preflight' => $this->preflight,
        ];
    }
}
