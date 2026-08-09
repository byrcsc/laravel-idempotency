<?php

namespace Byrcsc\Idempotency;

use Byrcsc\Idempotency\Contracts\IdempotencyStore;
use Byrcsc\Idempotency\Contracts\ResolvesFingerprint;
use Byrcsc\Idempotency\Contracts\ResolvesKey;
use Byrcsc\Idempotency\Contracts\ResolvesScope;
use Byrcsc\Idempotency\Events\ConflictDetected;
use Byrcsc\Idempotency\Events\RequestCompleted;
use Byrcsc\Idempotency\Events\RequestFailed;
use Byrcsc\Idempotency\Events\RequestStarted;
use Byrcsc\Idempotency\Events\ResponseReplayed;
use Byrcsc\Idempotency\Exceptions\IdempotencyConflict;
use Byrcsc\Idempotency\Exceptions\IdempotencyInProgress;
use Byrcsc\Idempotency\Exceptions\InvalidIdempotencyKey;
use Byrcsc\Idempotency\Exceptions\MissingIdempotencyKey;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class IdempotencyMiddleware
{
    private const MAX_WAIT_SECONDS = 10.0;

    public function __construct(
        private readonly IdempotencyStore $store,
        private readonly ResolvesKey $keys,
        private readonly ResolvesFingerprint $fingerprints,
        private readonly ResolvesScope $scopes,
        private readonly Dispatcher $events,
    ) {}

    public function handle(Request $request, Closure $next, string $mode = ''): Response
    {
        if (! in_array(strtoupper($request->method()), $this->methods(), true)) {
            return $this->responseFrom($next($request));
        }

        $key = $this->keys->resolve($request);

        if ($key === null) {
            if ($mode === 'required') {
                throw new MissingIdempotencyKey;
            }

            return $this->responseFrom($next($request));
        }

        if ($key === '' || ! mb_check_encoding($key, 'UTF-8')
            || mb_strlen($key, 'UTF-8') > $this->maxKeyLength()) {
            throw new InvalidIdempotencyKey;
        }

        $scope = $this->scopes->resolve($request);
        $fingerprint = $this->fingerprints->resolve($request);
        $claim = $this->store->claim($scope, $key, $fingerprint);

        return $this->transition($claim, $request, $next);
    }

    private function transition(
        ClaimResult $claim,
        Request $request,
        Closure $next,
    ): Response {
        if ($claim->isMismatch()) {
            $this->events->dispatch(new ConflictDetected($claim->record, $request));

            throw new IdempotencyConflict;
        }

        if ($claim->isCompleted()) {
            return $this->replay($claim->record, $request);
        }

        if ($claim->isPending()) {
            if ($this->inProgressMode() === 'wait') {
                return $this->wait($claim->record, $request, $next);
            }

            throw new IdempotencyInProgress($this->retryAfter($claim->record));
        }

        return $this->execute($claim->record, $request, $next);
    }

    private function execute(Record $record, Request $request, Closure $next): Response
    {
        try {
            $this->events->dispatch(new RequestStarted($record, $request));
            $response = $this->responseFrom($next($request));
        } catch (Throwable $exception) {
            $this->releaseAfterFailure($record, $request);

            throw $exception;
        }

        try {
            $shouldComplete = $this->shouldComplete($response);
        } catch (Throwable $exception) {
            $this->releaseAfterFailure($record, $request);

            throw $exception;
        }

        if ($shouldComplete) {
            $completedAt = CarbonImmutable::now();
            $stored = new StoredResponse(
                $response->getStatusCode(),
                $this->responseHeaders($response),
                (string) $response->getContent(),
            );

            try {
                $this->store->complete($record, $stored);
            } catch (Throwable $exception) {
                $this->releaseAfterFailure($record, $request);

                throw $exception;
            }

            $completed = $record->asCompleted(
                $stored,
                $completedAt,
                $completedAt->addSeconds($this->ttl()),
            );
            $this->events->dispatch(new RequestCompleted($completed, $request));

            return $response;
        }

        $this->releaseAfterFailure($record, $request);

        return $response;
    }

    private function replay(Record $record, Request $request): Response
    {
        if ($record->response === null) {
            throw new LogicException('A completed idempotency record has no stored response.');
        }

        $response = new Response(
            $record->response->body,
            $record->response->status,
            $record->response->headers,
        );
        $response->headers->set($this->replayedHeader(), 'true');
        $this->events->dispatch(new ResponseReplayed($record, $request));

        return $response;
    }

    private function wait(
        Record $pending,
        Request $request,
        Closure $next,
    ): Response {
        $deadline = microtime(true) + min($this->waitTimeout(), self::MAX_WAIT_SECONDS);

        while (microtime(true) < $deadline) {
            $remainingMicroseconds = (int) ceil(($deadline - microtime(true)) * 1_000_000);
            $pollMicroseconds = $this->pollIntervalMilliseconds() * 1000;
            usleep(max(1, min($pollMicroseconds, $remainingMicroseconds)));
            $claim = $this->store->claim(
                $pending->scope,
                $pending->key,
                $pending->fingerprint,
            );

            if ($claim->wasClaimed()) {
                $this->store->release($claim->record);

                throw new IdempotencyInProgress($this->retryAfter($pending));
            }

            if (! $claim->isPending()) {
                return $this->transition($claim, $request, $next);
            }

            $pending = $claim->record;
        }

        throw new IdempotencyInProgress($this->retryAfter($pending));
    }

    private function shouldComplete(Response $response): bool
    {
        $replayWhen = config('idempotency.replay_when');

        if ($replayWhen !== null) {
            if (! is_callable($replayWhen)) {
                throw new LogicException('Idempotency replay_when must be callable.');
            }

            $result = $replayWhen($response);

            if (! is_bool($result)) {
                throw new LogicException('Idempotency replay_when must return a boolean.');
            }

            return $result;
        }

        $status = $response->getStatusCode();

        return ($status >= 200 && $status < 300) || ($status >= 400 && $status < 500);
    }

    private function retryAfter(Record $record): int
    {
        return max(1, $record->expiresAt->getTimestamp() - time());
    }

    private function responseFrom(mixed $response): Response
    {
        if (! $response instanceof Response) {
            throw new LogicException('Idempotency middleware expects the next handler to return a response.');
        }

        return $response;
    }

    /** @return list<string> */
    private function methods(): array
    {
        $methods = config('idempotency.methods', ['POST', 'PATCH']);

        if (! is_array($methods) || ! array_is_list($methods)) {
            throw new LogicException('Idempotency methods must be a list.');
        }

        foreach ($methods as $method) {
            if (! is_string($method)) {
                throw new LogicException('Every idempotency method must be a string.');
            }
        }

        return array_map(strtoupper(...), $methods);
    }

    private function maxKeyLength(): int
    {
        $length = config('idempotency.key.max_length', 255);

        if (! is_int($length)) {
            throw new LogicException('Idempotency key max length must be an integer.');
        }

        return $length;
    }

    private function inProgressMode(): string
    {
        $mode = config('idempotency.on_in_progress', 'reject');

        if (! is_string($mode)) {
            throw new LogicException('Idempotency in-progress mode must be a string.');
        }

        return $mode;
    }

    private function waitTimeout(): float
    {
        $timeout = config('idempotency.wait.timeout', 5);

        if (! is_int($timeout) && ! is_float($timeout)) {
            throw new LogicException('Idempotency wait timeout must be numeric.');
        }

        return max(0.0, (float) $timeout);
    }

    private function pollIntervalMilliseconds(): int
    {
        $interval = config('idempotency.wait.poll_interval_ms', 150);

        if (! is_int($interval)) {
            throw new LogicException('Idempotency poll interval must be an integer.');
        }

        return max(1, $interval);
    }

    private function replayedHeader(): string
    {
        $header = config('idempotency.response.replayed_header', 'Idempotency-Replayed');

        if (! is_string($header) || $header === '') {
            throw new LogicException('The replayed response header must be a non-empty string.');
        }

        return $header;
    }

    private function ttl(): int
    {
        $ttl = config('idempotency.ttl', 86400);

        if (! is_int($ttl)) {
            throw new LogicException('The idempotency TTL must be an integer.');
        }

        return $ttl;
    }

    /** @return array<string, list<string>> */
    private function responseHeaders(Response $response): array
    {
        $headers = [];

        foreach ($response->headers->all() as $name => $values) {
            $headers[$name] = array_values(array_filter($values, is_string(...)));
        }

        return $headers;
    }

    private function releaseAfterFailure(Record $record, Request $request): void
    {
        $this->store->release($record);
        $this->events->dispatch(new RequestFailed($record, $request));
    }
}
