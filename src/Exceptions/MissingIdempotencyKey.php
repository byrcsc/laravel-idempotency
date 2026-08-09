<?php

namespace Byrcsc\Idempotency\Exceptions;

final class MissingIdempotencyKey extends IdempotencyException
{
    public function __construct()
    {
        parent::__construct('This route requires an Idempotency-Key header.');
    }

    protected function status(): int
    {
        return 400;
    }

    protected function title(): string
    {
        return 'Missing idempotency key';
    }
}
