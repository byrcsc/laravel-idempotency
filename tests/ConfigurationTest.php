<?php

use Byrcsc\Idempotency\Contracts\ResolvesKey;
use Byrcsc\Idempotency\IdempotencyServiceProvider;

it('rejects safe HTTP methods during package boot', function (string $method): void {
    config()->set('idempotency.methods', ['POST', $method]);
    $provider = app()->getProvider(IdempotencyServiceProvider::class);

    expect($provider)->toBeInstanceOf(IdempotencyServiceProvider::class);
    expect(fn () => $provider->packageBooted())
        ->toThrow(InvalidArgumentException::class, "HTTP method [{$method}] cannot use idempotency middleware.");
})->with(['GET', 'HEAD', 'OPTIONS']);

it('rejects a key length beyond the database column limit during package boot', function (): void {
    config()->set('idempotency.key.max_length', 256);
    $provider = app()->getProvider(IdempotencyServiceProvider::class);

    expect($provider)->toBeInstanceOf(IdempotencyServiceProvider::class);
    expect(fn () => $provider->packageBooted())
        ->toThrow(InvalidArgumentException::class, 'Idempotency key max length cannot exceed 255.');
});

it('rejects resolver classes that do not implement their contract', function (): void {
    config()->set('idempotency.resolvers.key', stdClass::class);
    $provider = app()->getProvider(IdempotencyServiceProvider::class);

    expect($provider)->toBeInstanceOf(IdempotencyServiceProvider::class);
    expect(fn () => $provider->packageBooted())
        ->toThrow(
            InvalidArgumentException::class,
            'The configured key resolver must implement ['.ResolvesKey::class.'].',
        );
});
