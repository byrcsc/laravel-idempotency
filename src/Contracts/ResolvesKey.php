<?php

namespace Byrcsc\Idempotency\Contracts;

use Illuminate\Http\Request;

interface ResolvesKey
{
    /**
     * Return the request's opaque idempotency key without normalization.
     *
     * Custom resolvers must return null only when no key was supplied. Key
     * validity and length are enforced by the middleware.
     */
    public function resolve(Request $request): ?string;
}
