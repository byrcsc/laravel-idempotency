<?php

namespace Byrcsc\Idempotency\Exceptions;

final class IdempotencyInProgress extends IdempotencyException
{
    public function __construct(private readonly int $retryAfter)
    {
        parent::__construct('A request with this idempotency key is still in progress.');
    }

    protected function status(): int
    {
        return 409;
    }

    protected function title(): string
    {
        return 'Idempotency request in progress';
    }

    protected function headers(): array
    {
        return ['Retry-After' => (string) $this->retryAfter];
    }
}
