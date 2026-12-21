<?php

declare(strict_types=1);

if (! function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}

require_once __DIR__ . '/../src/DTO/ExecutionResult.php';

use LibreNMS\Plugins\Semaphore\DTO\ExecutionResult;

$pass = 0;
$check = static function (bool $cond, string $label) use (&$pass): void {
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
};

$ok = ExecutionResult::success(['id' => 99, 'status' => 'running'], 12, 'uuid-1', false);
$check($ok->ok === true && $ok->statusCode === 200 && ($ok->task['id'] ?? 0) === 99, 'ExecutionResult::success fields');
$check($ok->toArray()['runUuid'] === 'uuid-1', 'ExecutionResult::toArray exposes runUuid');

$fail = ExecutionResult::failure('Timed out', 504, true);
$check($fail->ok === false && $fail->statusCode === 504 && $fail->ambiguous === true && $fail->error === 'Timed out', 'ExecutionResult::failure ambiguous timeout');

$cfg = require __DIR__ . '/../config/semaphore.php';
$check(($cfg['experimental_modules'] ?? true) === false, 'experimental_modules defaults to false');

echo "OK: v040-dto-and-flags passed ({$pass} assertions)\n";
