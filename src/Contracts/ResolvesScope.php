<?php

namespace Byrcsc\Idempotency\Contracts;

use Byrcsc\Idempotency\Scope;
use Illuminate\Http\Request;

interface ResolvesScope
{
    /**
     * Resolve the security boundary within which a key is unique.
     *
     * Custom resolvers must not place callers who cannot see each other's
     * responses in the same scope.
     */
    public function resolve(Request $request): Scope;
}
