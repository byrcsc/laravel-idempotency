<?php

namespace Byrcsc\Idempotency\Contracts;

use Byrcsc\Idempotency\ClaimResult;
use Byrcsc\Idempotency\Record;
use Byrcsc\Idempotency\Scope;
use Byrcsc\Idempotency\StoredResponse;

interface IdempotencyStore
{
    /**
     * Atomically claim a key within a scope.
     *
     * Implementations must create the pending record or return the record that
     * won a concurrent claim in one atomic operation. A check-then-set
     * implementation does not satisfy this contract.
     */
    public function claim(Scope $scope, string $key, string $fingerprint): ClaimResult;

    public function complete(Record $record, StoredResponse $response): void;

    public function release(Record $record): void;

    public function prune(): int;
}
