<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use Illuminate\Http\Response;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;

/**
 * Serves allowlisted, cacheable frontend JS modules directly from `resources/js/`
 * without requiring manual `vendor:publish` steps in LibreNMS.
 */
final class SemaphoreAssetController
{
    private const ALLOWED_ASSETS = [
        'console-controls.js',
        'console-highlight.js',
        'adhoc-table.js',
        'report-viewer.js',
        'change-impact.js',
        'task-poller.js',
        'review-step.js',
        'approvals.js',
        'ui-a11y.js',
        'settings-nav.js',
        'yaml-highlight.js',
    ];

    public function script(string $file): Response
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        if (! in_array($file, self::ALLOWED_ASSETS, true)) {
            abort(404);
        }

        $path = dirname(__DIR__, 3).'/resources/js/'.$file;
        if (! is_file($path) || ! is_readable($path)) {
            abort(404);
        }

        $body = (string) file_get_contents($path);
        $etag = '"'.sha1($body).'"';

        return response($body, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'private, max-age=3600',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
