<?php

use Byrcsc\Idempotency\IdempotencyServiceProvider;

it('boots the package service provider', function (): void {
    expect(app()->getProvider(IdempotencyServiceProvider::class))
        ->not->toBeNull();
});
