<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Exceptions;

use RuntimeException;

/**
 * Thrown when Semaphore returns a missing or mismatched --limit after creating a task.
 * ExecutionOrchestrator handles this as a critical ambiguous outcome: keeps device locks
 * held, preserves maintenance windows, records the task ID, and alerts the operator.
 */
final class LimitMismatchException extends RuntimeException
{
    public function __construct(
        public readonly int $taskId,
        public readonly string $expectedLimit,
        public readonly string $actualLimit,
        public readonly bool $stopSucceeded,
        string $message = '',
    ) {
        if ($message === '') {
            $stopNote = $stopSucceeded
                ? 'Stop request succeeded.'
                : 'Stop request FAILED or could not be confirmed — verify immediately in Semaphore!';
            $actualLabel = $actualLimit === '' ? '<empty>' : $actualLimit;
            $message = "Semaphore returned unexpected limit '{$actualLabel}' (expected '{$expectedLimit}') for task #{$taskId}. {$stopNote}";
        }
        parent::__construct($message);
    }
}
