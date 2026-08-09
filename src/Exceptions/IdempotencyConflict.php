<?php

namespace Byrcsc\Idempotency\Exceptions;

final class IdempotencyConflict extends IdempotencyException
{
    public function __construct()
    {
        parent::__construct('The idempotency key was already used for a different request.');
    }

    protected function status(): int
    {
        return 422;
    }

    protected function title(): string
    {
        return 'Idempotency conflict';
    }
}
