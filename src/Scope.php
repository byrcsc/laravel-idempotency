<?php

namespace Byrcsc\Idempotency;

use InvalidArgumentException;

final readonly class Scope
{
    public function __construct(public string $value)
    {
        if ($value === '') {
            throw new InvalidArgumentException('An idempotency scope cannot be empty.');
        }
    }
}
