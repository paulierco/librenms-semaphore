<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\PostRunValidationService;
use LibreNMS\Plugins\Semaphore\Services\RolloutStore;
use LibreNMS\Plugins\Semaphore\Services\RunRecordStore;
use LibreNMS\Plugins\Semaphore\Services\TemplatePolicyStore;

/**
 * Boots an isolated in-memory SQLite database via Illuminate Capsule, binds Laravel
 * DB and Schema facades, and executes all plugin migrations from database/migrations/.
 */
final class SqliteTestHarness
{
    public static function bootAndMigrate(): Capsule
    {
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $container = new Container();
        $container->instance('db', $capsule->getDatabaseManager());
        $container->bind('db.schema', static fn () => $capsule->getConnection()->getSchemaBuilder());
        $container->instance('cache', new class {
            /** @var array<string,mixed> */
            private array $store = [];

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->store[$key] ?? $default;
            }

            public function put(string $key, mixed $value, mixed $ttl = null): bool
            {
                $this->store[$key] = $value;

                return true;
            }

            public function add(string $key, mixed $value, mixed $ttl = null): bool
            {
                if (array_key_exists($key, $this->store)) {
                    return false;
                }
                $this->store[$key] = $value;

                return true;
            }

            public function forget(string $key): bool
            {
                unset($this->store[$key]);

                return true;
            }

            public function remember(string $key, mixed $ttl, callable $callback): mixed
            {
                if (array_key_exists($key, $this->store)) {
                    return $this->store[$key];
                }

                return $this->store[$key] = $callback();
            }
        });
        $container->instance('log', new class {
            /** @var list<array{message:string,context:array<string,mixed>}> */
            public array $warnings = [];

            /** @param array<string,mixed> $ctx */
            public function warning(string $msg, array $ctx = []): void
            {
                $this->warnings[] = ['message' => $msg, 'context' => $ctx];
            }

            /** @param array<string,mixed> $ctx */
            public function info(string $msg, array $ctx = []): void {}

            /** @param array<string,mixed> $ctx */
            public function error(string $msg, array $ctx = []): void {}
        });

        $gateFake = new class {
            /** @var ?callable(object,string,mixed):bool */
            public $policy = null;

            public function forUser(object $user): object
            {
                $policy = $this->policy;

                return new class($user, $policy) {
                    private object $user;
                    /** @var ?callable(object,string,mixed):bool */
                    private $policy;

                    public function __construct(object $user, ?callable $policy)
                    {
                        $this->user = $user;
                        $this->policy = $policy;
                    }

                    public function allows(string $ability, mixed $subject = null): bool
                    {
                        return $this->policy !== null ? (bool) ($this->policy)($this->user, $ability, $subject) : false;
                    }
                };
            }
        };
        $container->instance(\Illuminate\Contracts\Auth\Access\Gate::class, $gateFake);
        $container->instance('gate', $gateFake);

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        // Minimal LibreNMS `devices` table so post-flight snapshots and IP-mode authz run end-to-end
        if (! Schema::hasTable('devices')) {
            Schema::create('devices', static function (Blueprint $table): void {
                $table->unsignedBigInteger('device_id')->primary();
                $table->string('hostname', 128);
                $table->binary('ip')->nullable();
                $table->tinyInteger('status')->default(1);
                $table->tinyInteger('disabled')->default(0);
                $table->string('os', 64)->default('aos8');
                $table->string('version', 64)->default('8.10.1');
                $table->string('last_polled', 32)->nullable();
                $table->string('last_ping', 32)->nullable();
                $table->string('last_discovered', 32)->nullable();
            });
        }

        ChangeApprovalService::resetTableCheckCache();
        PostRunValidationService::resetSchemaCache();
        RolloutStore::resetTableCheckCache();
        RunRecordStore::resetTableCheckCache();
        TemplatePolicyStore::resetTableCheckCache();

        $migDir = dirname(__DIR__, 2) . '/database/migrations';
        $files = glob($migDir . '/*.php') ?: [];
        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $migration = require $file;
            if (is_object($migration) && method_exists($migration, 'up')) {
                $migration->up();
            }
        }

        return $capsule;
    }
}
