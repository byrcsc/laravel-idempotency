<?php

namespace Byrcsc\Idempotency;

enum RecordState: string
{
    case Pending = 'pending';
    case Completed = 'completed';
}
