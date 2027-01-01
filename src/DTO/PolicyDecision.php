<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\DTO;

use Illuminate\Http\JsonResponse;

/**
 * Outcome returned by PolicyGuard::evaluate().
 */
final class PolicyDecision
{
    public const CODE_OK = 'ok';
    public const CODE_COMPAT_OS_MISMATCH = 'compat_os_mismatch';
    public const CODE_COMPAT_MODEL_MISMATCH = 'compat_model_mismatch';
    public const CODE_MAX_PARALLEL_EXCEEDED = 'max_parallel_exceeded';
    public const CODE_MAINTENANCE_UNKNOWN = 'maintenance_unknown';
    public const CODE_MAINTENANCE_REQUIRED = 'maintenance_required';
    public const CODE_ALL_EXCLUDED_MAINTENANCE = 'all_excluded_maintenance';
    public const CODE_CONFIRM_MISMATCH = 'confirm_mismatch';

    /**
     * @param array<string,mixed> $details
     */
    public function __construct(
        public readonly bool $allowed,
        public readonly string $code = self::CODE_OK,
        public readonly string $message = '',
        public readonly int $httpStatus = 200,
        public readonly array $details = [],
    ) {}

    public static function allow(array $details = []): self
    {
        return new self(true, self::CODE_OK, '', 200, $details);
    }

    /** @param array<string,mixed> $details */
    public static function deny(string $code, string $message, int $httpStatus = 422, array $details = []): self
    {
        return new self(false, $code, $message, $httpStatus, $details);
    }

    public function toJsonResponse(): JsonResponse
    {
        $payload = array_merge([
            'ok' => false,
            'error' => $this->message,
            'error_code' => $this->code,
        ], $this->details);

        return response()->json($payload, $this->httpStatus);
    }
}
