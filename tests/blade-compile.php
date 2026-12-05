<?php

declare(strict_types=1);

$viewsDir = realpath(__DIR__.'/../resources/views');
if ($viewsDir === false) {
    fwrite(STDERR, "FAIL views directory not found\n");
    exit(1);
}

$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewsDir));
$files = [];
foreach ($iterator as $file) {
    if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
        $files[] = $file->getPathname();
    }
}
sort($files);

$failed = false;

foreach ($files as $path) {
    $rel = ltrim(str_replace($viewsDir, 'resources/views', $path), '/');
    $content = (string) file_get_contents($path);
    if (preg_match('/@php\s*\([^)\r\n]*\(/', $content, $m)) {
        fwrite(STDERR, "FAIL nested parentheses in inline @php(...) in {$rel}: {$m[0]}\n");
        $failed = true;
    } else {
        echo "PASS no nested parentheses in inline @php(...) in {$rel}\n";
    }
}

$librenmsRoot = getenv('LIBRENMS_ROOT') ?: '/opt/librenms';
if (is_file($librenmsRoot.'/vendor/autoload.php') && is_file($librenmsRoot.'/bootstrap/app.php')) {
    require $librenmsRoot.'/vendor/autoload.php';
    $app = require $librenmsRoot.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $compiler = $app['blade.compiler'];

    foreach ($files as $path) {
        $rel = ltrim(str_replace($viewsDir, 'resources/views', $path), '/');
        $compiled = $compiler->compileString((string) file_get_contents($path));
        $tmp = tempnam(sys_get_temp_dir(), 'sem_blade_');
        if ($tmp === false) {
            fwrite(STDERR, "FAIL could not create temp file for {$rel}\n");
            exit(1);
        }
        file_put_contents($tmp, $compiled);
        $out = [];
        $code = 1;
        exec('php -l '.escapeshellarg($tmp).' 2>&1', $out, $code);
        @unlink($tmp);
        if ($code !== 0) {
            fwrite(STDERR, "FAIL Blade syntax error in {$rel}: ".implode(' | ', $out)."\n");
            $failed = true;
        } else {
            echo "PASS Blade compiles cleanly: {$rel}\n";
        }
    }
}

if ($failed) {
    exit(1);
}
echo "All Blade compilation checks passed.\n";
