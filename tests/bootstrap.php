<?php

declare(strict_types=1);

$root = dirname(__DIR__);

if (! function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}

if (! function_exists('config')) {
    $GLOBALS['__semaphore_test_config'] = [];

    function config(string $key, mixed $default = null): mixed
    {
        return $GLOBALS['__semaphore_test_config'][$key] ?? $default;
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
