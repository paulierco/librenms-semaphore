<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use Illuminate\Http\Request;
use LibreNMS\Plugins\Semaphore\Http\Middleware\EnsureNotReadOnly;
use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
use LibreNMS\Plugins\Semaphore\Services\SettingsService;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class ReadOnlyCoverageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__semaphore_test_config'] = [
            'semaphore.read_only_mode' => true,
            'semaphore.project_id' => '3',
        ];
    }

    public function testEveryNonGetRouteInWebPhpIsCoveredByEnsureNotReadOnlyMiddleware(): void
    {
        $routesSrc = (string) file_get_contents(dirname(__DIR__, 2).'/routes/web.php');

        // Confirm the authenticated group registers EnsureNotReadOnly::class
        self::assertStringContainsString(
            "Route::middleware(['web', 'auth', EnsureNotReadOnly::class])->group(",
            $routesSrc,
            'Authenticated route group must attach EnsureNotReadOnly middleware'
        );

        // Extract all Route::(post|put|patch|delete) definitions and verify each has a ->name(...)
        // and lies inside the EnsureNotReadOnly group (before the closing `});` of the group).
        $groupStart = strpos($routesSrc, "Route::middleware(['web', 'auth', EnsureNotReadOnly::class])->group(");
        $apiStart = strpos($routesSrc, "Route::middleware(['api'])");
        self::assertNotFalse($groupStart);
        self::assertNotFalse($apiStart);

        $beforeGroup = substr($routesSrc, 0, $groupStart);
        $afterGroup = substr($routesSrc, $apiStart);
        self::assertDoesNotMatchRegularExpression('/Route::(post|put|patch|delete)\s*\(/i', $beforeGroup);
        self::assertDoesNotMatchRegularExpression('/Route::(post|put|patch|delete)\s*\(/i', $afterGroup);

        $groupBody = substr($routesSrc, $groupStart, $apiStart - $groupStart);
        preg_match_all('/Route::(post|put|patch|delete)\s*\([^;]+?->name\(\'([^\']+)\'\)/si', $groupBody, $matches, PREG_SET_ORDER);
        self::assertGreaterThan(30, count($matches), 'Expected to find all mutating plugin routes inside web.php');

        $seenNames = [];
        foreach ($matches as $m) {
            $seenNames[$m[2]] = strtoupper($m[1]);
        }

        // Every allow-listed name must actually exist in web.php (no stale entries)
        foreach (array_keys(EnsureNotReadOnly::ALLOW_LIST) as $allowedName) {
            self::assertArrayHasKey($allowedName, $seenNames, "Allow-list route '{$allowedName}' missing from routes/web.php");
        }

        // Specifically verify previously unprotected routes are NOT on the allow-list
        $mustBlock = [
            'semaphore.schedules.store',
            'semaphore.schedules.toggle',
            'semaphore.schedules.destroy',
            'semaphore.device.rediscover',
            'semaphore.policies.store',
            'semaphore.policies.destroy',
            'semaphore.calendars.store',
            'semaphore.calendars.destroy',
            'semaphore.firmware.store',
            'semaphore.firmware.import',
            'semaphore.firmware.destroy',
            'semaphore.plans.store',
            'semaphore.plans.verify',
            'semaphore.approvals.approve',
            'semaphore.device.run',
            'semaphore.group.run',
            'semaphore.adhoc.run',
        ];
        foreach ($mustBlock as $name) {
            self::assertArrayHasKey($name, $seenNames, "Expected route '{$name}' in web.php");
            self::assertArrayNotHasKey($name, EnsureNotReadOnly::ALLOW_LIST, "Route '{$name}' must be blocked in read-only mode");
        }
    }

    public function testMiddlewareBlocksMutationsAndPermitsExplicitAllowList(): void
    {
        $mw = new EnsureNotReadOnly();
        $pass = static fn (): Response => new Response('ok', 200);

        // GET passes
        $getReq = $this->makeRequest('GET', '/plugin/semaphore/history', 'semaphore.history');
        self::assertSame(200, $mw->handle($getReq, $pass)->getStatusCode());

        // Blocked mutating routes return HTTP 423
        foreach ([
            ['POST', '/plugin/semaphore/schedules', 'semaphore.schedules.store'],
            ['POST', '/plugin/semaphore/schedules/5/toggle', 'semaphore.schedules.toggle'],
            ['POST', '/plugin/semaphore/device/1/rediscover', 'semaphore.device.rediscover'],
            ['POST', '/plugin/semaphore/policies', 'semaphore.policies.store'],
            ['POST', '/plugin/semaphore/calendars', 'semaphore.calendars.store'],
            ['POST', '/plugin/semaphore/firmware/policies', 'semaphore.firmware.store'],
            ['POST', '/plugin/semaphore/plans', 'semaphore.plans.store'],
            ['POST', '/plugin/semaphore/approvals/9/approve', 'semaphore.approvals.approve'],
        ] as [$method, $uri, $name]) {
            $resp = $mw->handle($this->makeRequest($method, $uri, $name), $pass);
            self::assertSame(423, $resp->getStatusCode(), "Expected 423 for {$name} in read-only mode");
        }

        // Explicitly allow-listed routes pass
        foreach (array_keys(EnsureNotReadOnly::ALLOW_LIST) as $name) {
            $resp = $mw->handle($this->makeRequest('POST', '/plugin/semaphore/test', $name), $pass);
            self::assertSame(200, $resp->getStatusCode(), "Expected allow-listed route {$name} to pass in read-only mode");
        }

        // When read-only mode is OFF, mutations pass
        $GLOBALS['__semaphore_test_config']['semaphore.read_only_mode'] = false;
        $resp = $mw->handle($this->makeRequest('POST', '/plugin/semaphore/schedules', 'semaphore.schedules.store'), $pass);
        self::assertSame(200, $resp->getStatusCode());
    }

    public function testPauseAndRestoreSchedulesOnlyTouchesPreviouslyActiveSchedules(): void
    {
        $calls = [];
        $fakeClient = new class($calls) extends SemaphoreClient {
            /** @var list<array{method:string,path:string,payload:array<string,mixed>}> */
            private array $calls;

            /** @param list<array{method:string,path:string,payload:array<string,mixed>}> $calls */
            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function get(string $path): array
            {
                if ($path === 'project/3/schedules') {
                    return [
                        ['id' => 11, 'name' => 'Nightly Backup', 'cron' => '0 2 * * *', 'active' => true, 'template_id' => 1],
                        ['id' => 12, 'name' => 'Already Paused', 'cron' => '0 3 * * *', 'active' => false, 'template_id' => 2],
                    ];
                }

                return [];
            }

            public function put(string $path, array $payload = []): array
            {
                $this->calls[] = ['method' => 'PUT', 'path' => $path, 'payload' => $payload];

                return [];
            }
        };

        $tasks = new TaskService($fakeClient);
        $paused = SettingsService::pauseActiveSchedulesForReadOnly($tasks);
        self::assertSame([3 => [11]], $paused);
        self::assertCount(1, $calls);
        self::assertSame('project/3/schedules/11/active', $calls[0]['path']);
        self::assertFalse($calls[0]['payload']['active']);

        $remaining = SettingsService::restorePausedSchedules($paused, $tasks);
        self::assertSame([], $remaining);
        self::assertCount(2, $calls);
        self::assertSame('project/3/schedules/11/active', $calls[1]['path']);
        self::assertTrue($calls[1]['payload']['active']);
    }

    public function testPauseAndRestoreRetainFailedIdsAndCollectErrors(): void
    {
        $fakeClient = new class extends SemaphoreClient {
            public function __construct() {}

            public function get(string $path): array
            {
                if ($path === 'project/3/schedules') {
                    return [
                        ['id' => 21, 'name' => 'OK Pause', 'cron' => '0 1 * * *', 'active' => true, 'template_id' => 1],
                        ['id' => 22, 'name' => 'Fail Pause', 'cron' => '0 2 * * *', 'active' => true, 'template_id' => 1],
                        ['id' => 23, 'name' => 'OK Pause 2', 'cron' => '0 3 * * *', 'active' => true, 'template_id' => 1],
                    ];
                }

                return [];
            }

            public function put(string $path, array $payload = []): array
            {
                if (str_contains($path, 'schedules/22') && ($payload['active'] ?? true) === false) {
                    throw new \RuntimeException('Semaphore 500 on pause');
                }
                if (str_contains($path, 'schedules/23') && ($payload['active'] ?? false) === true) {
                    throw new \RuntimeException('Semaphore 503 on restore');
                }

                return [];
            }
        };

        $tasks = new TaskService($fakeClient);
        $pauseErrors = [];
        $paused = SettingsService::pauseActiveSchedulesForReadOnly($tasks, $pauseErrors);
        self::assertSame([3 => [21, 23]], $paused, 'Must continue pausing remaining schedules and record only paused IDs');
        self::assertCount(1, $pauseErrors);
        self::assertStringContainsString('#22', $pauseErrors[0]);

        $restoreErrors = [];
        $remaining = SettingsService::restorePausedSchedules($paused, $tasks, $restoreErrors);
        self::assertSame([3 => [23]], $remaining, 'Failed restore MUST keep unprocessed schedule ID #23');
        self::assertCount(1, $restoreErrors);
        self::assertStringContainsString('#23', $restoreErrors[0]);
    }

    private function makeRequest(string $method, string $uri, string $routeName): Request
    {
        $req = Request::create($uri, $method, [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $route = new class($routeName) {
            public function __construct(private readonly string $name) {}

            public function getName(): string
            {
                return $this->name;
            }
        };
        $req->setRouteResolver(static fn (): object => $route);

        return $req;
    }
}
