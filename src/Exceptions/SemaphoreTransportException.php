<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Exceptions;

use RuntimeException;

/**
 * Thrown when a network/timeout error occurs talking to Semaphore UI.
 * Submission outcome is ambiguous (Semaphore may have accepted the task),
 * so callers must NOT blindly tear down maintenance windows.
 */
final class SemaphoreTransportException extends RuntimeException
{
}
