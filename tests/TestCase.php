<?php

namespace Byrcsc\Idempotency\Tests;

use Byrcsc\Idempotency\IdempotencyServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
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
}
