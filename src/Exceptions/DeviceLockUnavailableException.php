<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Exceptions;

use RuntimeException;

/**
 * Thrown when the shared device concurrency locking backend (Cache/Redis and DB fallback)
 * is unavailable. Execution MUST fail closed (HTTP 503) rather than proceeding unlocked.
 */
final class DeviceLockUnavailableException extends RuntimeException
{
}
