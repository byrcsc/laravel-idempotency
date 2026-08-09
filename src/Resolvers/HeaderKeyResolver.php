<?php

namespace Byrcsc\Idempotency\Resolvers;

use Byrcsc\Idempotency\Contracts\ResolvesKey;
use Illuminate\Http\Request;
use LogicException;

final class HeaderKeyResolver implements ResolvesKey
{
    public function resolve(Request $request): ?string
    {
        $header = config('idempotency.header', 'Idempotency-Key');

        if (! is_string($header) || $header === '') {
            throw new LogicException('The idempotency header name must be a non-empty string.');
        }

        return $request->headers->get($header);
    }
}
