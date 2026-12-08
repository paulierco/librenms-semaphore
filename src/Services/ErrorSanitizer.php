<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * Logs full technical exception details server-side with a correlation ID
 * and returns a sanitized, safe error message to the browser.
 */
final class ErrorSanitizer
{
    public static function correlationId(): string
    {
        try {
            return 'sem-'.bin2hex(random_bytes(4));
        } catch (\Throwable) {
            return 'sem-'.substr(md5(uniqid('', true)), 0, 8);
        }
    }

    /**
     * Log full exception server-side and return a sanitized message with correlation ID.
     *
     * @param array<string,mixed> $context
     * @return array{message:string,correlationId:string}
     */
    public static function capture(\Throwable $e, string $publicMessage, array $context = []): array
    {
        $ref = self::correlationId();
        try {
            if (class_exists(Log::class)) {
                Log::error("Semaphore plugin error [{$ref}]: {$e->getMessage()}", $context + [
                    'correlation_id' => $ref,
                    'exception' => get_class($e),
                    'code' => $e->getCode(),
                ]);
            }
        } catch (\Throwable) {
            // Ignore in CLI unit tests without Laravel Log facade.
        }

        return [
            'message' => "{$publicMessage} (ref: {$ref})",
            'correlationId' => $ref,
        ];
    }

    /**
     * @param array<string,mixed> $context
     * @param array<string,mixed> $extra
     */
    public static function json(\Throwable $e, string $publicMessage, int $status = 502, array $context = [], array $extra = []): JsonResponse
    {
        $captured = self::capture($e, $publicMessage, $context);

        return response()->json([
            'ok' => false,
            'error' => $captured['message'],
            'correlation_id' => $captured['correlationId'],
        ] + $extra, $status);
    }
}
