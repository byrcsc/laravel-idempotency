<?php

namespace Byrcsc\Idempotency\Tests\Support;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;

final class TestUser implements AuthenticatableContract
{
    use Authenticatable;

    public function __construct(public int $id) {}

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): int
    {
        return $this->id;
    }
}
