<?php

namespace Byrcsc\Idempotency\Resolvers;

use Byrcsc\Idempotency\Contracts\ResolvesScope;
use Byrcsc\Idempotency\Scope;
use Illuminate\Http\Request;
use LogicException;

final class UserOrSessionScopeResolver implements ResolvesScope
{
    public function resolve(Request $request): Scope
    {
        $user = $request->user();

        if ($user !== null) {
            $identifier = $user->getAuthIdentifier();

            if (! is_int($identifier) && ! is_string($identifier)) {
                throw new LogicException('The authenticated user identifier must be an integer or string.');
            }

            return new Scope('user:'.$identifier);
        }

        if (! $request->hasSession()) {
            throw new LogicException('Guest idempotency requires a session-backed request.');
        }

        return new Scope('guest:'.$request->session()->getId());
    }
}
