<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\Services\ReportService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReportServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__semaphore_test_config'] = [
            'semaphore.url' => 'https://sem.example.test',
            'semaphore.allow_http' => false,
            'semaphore.ca_bundle' => '',
            'semaphore.redact_logs' => true,
            'semaphore.reports_api_url' => '',
            'semaphore.reports_api_token' => 'reports-secret-token',
            'semaphore.reports_api_port' => 8767,
            'semaphore.reports_api_timeout_seconds' => 10,
            'semaphore.reports_api_max_bytes' => 5242880,
        ];
    }

    public function testDerivesHttpsUrlFromSemaphoreUrlWhenReportsUrlEmpty(): void
    {
        $svc = new ReportService();
        $cfg = $svc->apiConfig();
        self::assertNotNull($cfg);
        self::assertSame('https://sem.example.test:8767', $cfg['url']);
        self::assertSame(['allow_redirects' => false], $cfg['options']);
    }

    public function testRejectsPlainHttpReportsUrlWhenAllowHttpDisabled(): void
    {
        $GLOBALS['__semaphore_test_config']['semaphore.reports_api_url'] = 'http://runner.internal:8767';
        $GLOBALS['__semaphore_test_config']['semaphore.allow_http'] = false;

        $svc = new ReportService();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('HTTPS');
        $svc->apiConfig();
    }

    public function testRejectsNonHttpSchemes(): void
    {
        $GLOBALS['__semaphore_test_config']['semaphore.reports_api_url'] = 'file:///etc/passwd';
        $GLOBALS['__semaphore_test_config']['semaphore.allow_http'] = true;

        $svc = new ReportService();
        $this->expectException(InvalidArgumentException::class);
        $svc->apiConfig();
    }

    public function testFailsClosedWhenCaBundleIsUnreadable(): void
    {
        $GLOBALS['__semaphore_test_config']['semaphore.ca_bundle'] = '/nonexistent/path/to/ca-bundle.pem';

        $svc = new ReportService();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('missing or unreadable');
        $svc->apiConfig();
    }

    public function testBlocksRedirectsAndPassesAllowRedirectsFalseOption(): void
    {
        $capturedOptions = null;
        $svc = new ReportService(static function (string $url, array $query, array $headers, array $options) use (&$capturedOptions): array {
            $capturedOptions = $options;

            return ['status' => 302, 'body' => '', 'headers' => ['Location' => 'https://evil.example/steal']];
        });

        try {
            $svc->listFiles(['sw1.example']);
            self::fail('Expected redirect response to throw RuntimeException');
        } catch (RuntimeException $e) {
            self::assertSame(502, $e->getCode());
            self::assertStringContainsString('redirect', strtolower($e->getMessage()));
            self::assertSame(['allow_redirects' => false], $capturedOptions);
        }
    }

    public function testEnforcesResponseSizeCapOnContentLengthAndBody(): void
    {
        $GLOBALS['__semaphore_test_config']['semaphore.reports_api_max_bytes'] = 65536;

        $svcHeader = new ReportService(static fn (): array => [
            'status' => 200,
            'body' => 'small',
            'headers' => ['Content-Length' => '999999'],
        ]);
        try {
            $svcHeader->fetchFile('sw1.example.txt', ['sw1.example']);
            self::fail('Expected oversized Content-Length to fail');
        } catch (RuntimeException $e) {
            self::assertSame(413, $e->getCode());
        }

        $svcBody = new ReportService(static fn (): array => [
            'status' => 200,
            'body' => str_repeat('A', 70000),
            'headers' => [],
        ]);
        try {
            $svcBody->fetchFile('sw1.example.txt', ['sw1.example']);
            self::fail('Expected oversized body to fail');
        } catch (RuntimeException $e) {
            self::assertSame(413, $e->getCode());
        }
    }

    public function testFileBelongsToHostsRejectsTraversalAndForeignHosts(): void
    {
        $hosts = ['sw1.example'];
        self::assertTrue(ReportService::fileBelongsToHosts('sw1.example.txt', $hosts));
        self::assertTrue(ReportService::fileBelongsToHosts('.pre_sw1.example.json', $hosts));
        self::assertTrue(ReportService::fileBelongsToHosts('sw1.example_aos6_transcript.log', $hosts));

        self::assertFalse(ReportService::fileBelongsToHosts('../sw1.example.txt', $hosts));
        self::assertFalse(ReportService::fileBelongsToHosts('sw2.example.txt', $hosts));
        self::assertFalse(ReportService::fileBelongsToHosts("sw1.example.txt\0.png", $hosts));
        self::assertFalse(ReportService::fileBelongsToHosts('/etc/passwd', $hosts));
        self::assertFalse(ReportService::fileBelongsToHosts('', $hosts));
    }

    public function testListFilesFiltersOutForeignHostFilesAndFetchFileRedactsSecrets(): void
    {
        $svc = new ReportService(static function (string $url): array {
            if (str_ends_with($url, '/list')) {
                return [
                    'status' => 200,
                    'body' => (string) json_encode([
                        'ok' => true,
                        'files' => [
                            ['host' => 'sw1.example', 'name' => 'sw1.example.txt', 'kind' => 'report', 'size' => 120, 'mtime' => 1700000000],
                            ['host' => 'sw2.example', 'name' => 'sw2.example.txt', 'kind' => 'report', 'size' => 120, 'mtime' => 1700000000],
                            ['host' => 'sw1.example', 'name' => '../secret.txt', 'kind' => 'report', 'size' => 10, 'mtime' => 1700000000],
                        ],
                    ]),
                ];
            }

            return [
                'status' => 200,
                'body' => "Switch report\nenable secret 5 \$1\$abc\$supersecret\nOK",
            ];
        });

        $files = $svc->listFiles(['sw1.example']);
        self::assertCount(1, $files);
        self::assertSame('sw1.example.txt', $files[0]['name']);

        $fetched = $svc->fetchFile('sw1.example.txt', ['sw1.example']);
        self::assertSame('text/plain; charset=utf-8', $fetched['contentType']);
        self::assertStringNotContainsString('$1$abc$supersecret', $fetched['body']);
        self::assertStringContainsString('Switch report', $fetched['body']);
    }
}
