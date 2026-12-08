<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Exceptions;

use RuntimeException;

/**
 * Thrown when Semaphore UI returns a definitive non-2xx HTTP response (4xx/5xx).
 * Safe to treat as a rejected request for compensating cleanup.
 */
final class SemaphoreHttpException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
