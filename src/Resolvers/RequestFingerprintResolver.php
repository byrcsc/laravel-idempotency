<?php

namespace Byrcsc\Idempotency\Resolvers;

use Byrcsc\Idempotency\Contracts\ResolvesFingerprint;
use Illuminate\Http\Request;

final class RequestFingerprintResolver implements ResolvesFingerprint
{
    public function resolve(Request $request): string
    {
        $hash = hash_init('sha256');
        $contentType = $request->headers->get('Content-Type') ?? '';

        foreach ([
            $request->getMethod(),
            $request->getPathInfo(),
            $request->getQueryString() ?? '',
            $contentType,
            $request->getContent(),
        ] as $field) {
            hash_update($hash, pack('N', strlen($field)));
            hash_update($hash, $field);
        }

        return hash_final($hash);
    }
}
