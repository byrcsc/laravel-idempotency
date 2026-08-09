<?php

namespace Byrcsc\Idempotency\Tests;

use Byrcsc\Idempotency\Contracts\IdempotencyStore;
use Byrcsc\Idempotency\DatabaseStore;
use Byrcsc\Idempotency\Tests\Contracts\IdempotencyStoreContractTestCase;

class DatabaseStoreTest extends IdempotencyStoreContractTestCase
{
    protected function store(): IdempotencyStore
    {
        return app(DatabaseStore::class);
    }
}
