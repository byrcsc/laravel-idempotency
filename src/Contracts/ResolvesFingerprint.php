<?php

namespace Byrcsc\Idempotency\Contracts;

use Illuminate\Http\Request;

interface ResolvesFingerprint
{
    /**
     * Return a deterministic fingerprint for the request's logical payload.
     *
     * Equal requests must always produce the same value. Any request change
     * that must not replay under the same key must produce a different value.
     */
    public function resolve(Request $request): string;
}
