<?php

namespace Byrcsc\Idempotency\Exceptions;

final class InvalidIdempotencyKey extends IdempotencyException
{
    public function __construct()
    {
        parent::__construct('The Idempotency-Key header is malformed or too long.');
    }

    protected function status(): int
    {
        return 400;
    }

    protected function title(): string
    {
        return 'Invalid idempotency key';
    }
}
