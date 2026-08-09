<?php

namespace Byrcsc\Idempotency\Tests\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class InvocationCounter
{
    public int $count = 0;

    public int $status = 201;

    public string $body = 'created';

    public function respond(Request $request): Response
    {
        $this->count++;

        return response($this->body, $this->status, ['X-Controller' => 'executed']);
    }
}
