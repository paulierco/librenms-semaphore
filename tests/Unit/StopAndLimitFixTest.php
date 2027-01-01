<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Facade;
use LibreNMS\Plugins\Semaphore\Exceptions\LimitMismatchException;
use LibreNMS\Plugins\Semaphore\Services\SemaphoreClient;
use LibreNMS\Plugins\Semaphore\Services\TaskService;
use PHPUnit\Framework\TestCase;

final class StopAndLimitFixTest extends TestCase
{
    /** @var list<array{method:string,url:string,body:string}> */
    private array $log = [];

    protected function setUp(): void
    {
        $GLOBALS['__semaphore_test_config'] = [
            'semaphore.url' => 'https://sem.example.net',
            'semaphore.token' => 'tok-part-d',
            'semaphore.project_id' => 3,
            'semaphore.allow_http' => false,
            'semaphore.ca_bundle' => '',
            'semaphore.timeout_seconds' => 10,
            'semaphore.allowed_templates' => '10',
        ];
        $this->log = [];
    }

    private function bindHttp(callable $handler): void
    {
        $container = new Container();
        $factory = new HttpFactory();
        $factory->fake(function (Request $req) use ($handler) {
            $this->log[] = [
                'method' => $req->method(),
                'url' => $req->url(),
                'body' => $req->body(),
            ];

            return $handler($req);
        });
        $container->instance(HttpFactory::class, $factory);
        $container->instance('http', $factory);
        $container->instance('cache', new class {
            public function get(string $k, mixed $d = null): mixed { return $d; }
            public function put(string $k, mixed $v, mixed $t = null): bool { return true; }
            public function remember(string $k, mixed $t, callable $cb): mixed { return $cb(); }
            public function forget(string $k): bool { return true; }
        });
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
    }

    public function testStopAndStopAllSendForceFalseJsonObjectNeverEmptyArray(): void
    {
        $this->bindHttp(static fn (Request $req) => HttpFactory::response([], 200));

        $svc = new TaskService(new SemaphoreClient());
        $svc->stopTask(42, 3);
        $svc->stopTemplateTasks(10, 3);

        self::assertCount(2, $this->log);
        self::assertSame('{"force":false}', $this->log[0]['body'], 'stopTask must send {"force":false}, never []');
        self::assertSame('{"force":false}', $this->log[1]['body'], 'stopTemplateTasks must send {"force":false}, never []');

        // Also ensure a raw empty POST payload never encodes as []
        (new SemaphoreClient())->post('project/3/tasks/99/stop', []);
        self::assertSame('{}', $this->log[2]['body'], 'Empty POST payload must encode as {}, never []');
    }

    public function testTriggerAcceptsParamsLimitAsStringAndArrayAndSendsForceFalseOnMismatch(): void
    {
        $case = 'string';
        $this->bindHttp(static function (Request $req) use (&$case) {
            if ($req->method() === 'GET' && str_ends_with($req->url(), '/templates')) {
                return HttpFactory::response([
                    ['id' => 10, 'name' => 'T10', 'task_params' => ['allow_override_limit' => true]],
                ], 200);
            }
            if ($req->method() === 'POST' && str_ends_with($req->url(), '/tasks')) {
                return HttpFactory::response(['id' => 77, 'template_id' => 10, 'status' => 'waiting', 'limit' => ''], 201);
            }
            if ($req->method() === 'GET' && str_ends_with($req->url(), '/tasks/77')) {
                if ($case === 'string') {
                    return HttpFactory::response(['id' => 77, 'template_id' => 10, 'status' => 'running', 'limit' => '', 'params' => ['limit' => 'sw-01,sw-02']], 200);
                }
                if ($case === 'array') {
                    return HttpFactory::response(['id' => 77, 'template_id' => 10, 'status' => 'running', 'limit' => '', 'params' => ['limit' => ['sw-01', 'sw-02']]], 200);
                }

                return HttpFactory::response(['id' => 77, 'template_id' => 10, 'status' => 'running', 'limit' => '', 'params' => ['limit' => ['other-sw']]], 200);
            }

            return HttpFactory::response([], 200);
        });

        $svc = new TaskService(new SemaphoreClient());

        $case = 'string';
        $t1 = $svc->trigger(10, ['sw-01', 'sw-02'], 'admin', false, false, null, null, 3);
        self::assertSame(77, $t1['id']);

        $case = 'array';
        $t2 = $svc->trigger(10, ['sw-01', 'sw-02'], 'admin', false, false, null, null, 3);
        self::assertSame(77, $t2['id']);

        $this->log = [];
        $case = 'mismatch';
        $threw = false;
        try {
            $svc->trigger(10, ['sw-01', 'sw-02'], 'admin', false, false, null, null, 3);
        } catch (LimitMismatchException) {
            $threw = true;
        }
        self::assertTrue($threw, 'Expected LimitMismatchException on wrong params.limit');
        $stops = array_values(array_filter($this->log, static fn ($r) => str_ends_with($r['url'], '/tasks/77/stop')));
        self::assertCount(1, $stops);
        self::assertSame('{"force":false}', $stops[0]['body'], 'Limit mismatch auto-stop must send {"force":false}');
    }
}
