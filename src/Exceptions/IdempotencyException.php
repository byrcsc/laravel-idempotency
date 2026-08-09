<?php

namespace Byrcsc\Idempotency\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** @internal */
abstract class IdempotencyException extends RuntimeException
{
    /**
     * @return array<string, string>
     */
    protected function headers(): array
    {
        return [];
    }

    abstract protected function status(): int;

    abstract protected function title(): string;

    public function render(Request $request): JsonResponse
    {
        $response = new JsonResponse([
            'type' => 'about:blank',
            'title' => $this->title(),
            'status' => $this->status(),
            'detail' => $this->getMessage(),
        ], $this->status(), $this->headers());
        $response->headers->set('Content-Type', 'application/problem+json');

        return $response;
    }
}
