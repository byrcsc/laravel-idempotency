<?php

namespace Byrcsc\Idempotency\Events;

use Byrcsc\Idempotency\Record;
use Illuminate\Http\Request;

/** @internal */
abstract readonly class IdempotencyEvent
{
    public function __construct(
        public Record $record,
        public Request $request,
    ) {}
}
