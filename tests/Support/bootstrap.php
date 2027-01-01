<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$autoload = $root . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

if (! function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}

if (! function_exists('config')) {
    $GLOBALS['__semaphore_test_config'] = [];

    function config(string|array $key, mixed $default = null): mixed
    {
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                $GLOBALS['__semaphore_test_config'][(string) $k] = $v;
            }

            return null;
        }

        return $GLOBALS['__semaphore_test_config'][$key] ?? $default;
    }
}

if (! function_exists('now')) {
    function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}

if (! function_exists('response')) {
    function response(mixed $content = '', int $status = 200, array $headers = []): object
    {
        return new class {
            /** @param array<string,mixed> $data @param array<string,string> $headers */
            public function json(array $data = [], int $status = 200, array $headers = []): \Illuminate\Http\JsonResponse
            {
                return new \Illuminate\Http\JsonResponse($data, $status, $headers);
            }
        };
    }
}

spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'LibreNMS\\Plugins\\Semaphore\\';
    if (! str_starts_with($class, $prefix)) {
        return;
    }
    $rel = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    $file = $root . '/src/' . $rel;
    if (is_file($file)) {
        require_once $file;
    }
});

require_once __DIR__ . '/FakeLibreNmsModels.php';
require_once __DIR__ . '/SqliteTestHarness.php';
