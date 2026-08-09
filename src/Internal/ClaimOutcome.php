<?php

namespace Byrcsc\Idempotency\Internal;

/** @internal */
enum ClaimOutcome
{
    case Claimed;
    case Pending;
    case Completed;
    case Mismatch;
    case TakenOver;
}
