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
}
