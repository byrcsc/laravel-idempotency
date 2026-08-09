<?php

namespace Byrcsc\Idempotency\Tests;

use Byrcsc\Idempotency\IdempotencyServiceProvider;
use Byrcsc\Idempotency\Tests\Support\InvocationCounter;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Orchestra\Testbench\TestCase as Orchestra;
use RuntimeException;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(InvocationCounter::class, new InvocationCounter);
    }

    protected function getPackageProviders($app): array
    {
        return [IdempotencyServiceProvider::class];
    }

    protected function defineDatabaseMigrations(): void
    {
        $migration = include __DIR__.'/../database/migrations/create_idempotency_records_table.php.stub';
        $migration->down();
        $migration->up();
    }

    protected function defineRoutes($router): void
    {
        /** @var Router $router */
        $router->match(['GET', 'POST', 'PATCH'], '/orders', function (Request $request): mixed {
            return app(InvocationCounter::class)->respond($request);
        })->middleware([StartSession::class, 'idempotency']);

        $router->post('/required-orders', function (Request $request): mixed {
            return app(InvocationCounter::class)->respond($request);
        })->middleware([StartSession::class, 'idempotency:required']);

        $router->post('/throwing-orders', function (): never {
            app(InvocationCounter::class)->count++;

            throw new RuntimeException('Controller failed.');
        })->middleware([StartSession::class, 'idempotency']);
    }
}
