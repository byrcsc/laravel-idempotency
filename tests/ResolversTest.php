<?php

use Byrcsc\Idempotency\Resolvers\HeaderKeyResolver;
use Byrcsc\Idempotency\Resolvers\RequestFingerprintResolver;
use Byrcsc\Idempotency\Resolvers\UserOrSessionScopeResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;

it('resolves the idempotency key as an opaque header value', function (): void {
    $resolver = new HeaderKeyResolver;
    $request = Request::create('/orders', 'POST');

    expect($resolver->resolve($request))->toBeNull();

    $request->headers->set('Idempotency-Key', '  Key-AbC  ');

    expect($resolver->resolve($request))->toBe('  Key-AbC  ');
});

it('fingerprints method path query content type and exact body bytes', function (): void {
    $resolver = new RequestFingerprintResolver;
    $original = Request::create(
        '/orders?expand=items',
        'POST',
        server: ['CONTENT_TYPE' => 'application/json'],
        content: '{"sku":"A-100","qty":1}',
    );

    $same = Request::create(
        '/orders?expand=items',
        'POST',
        server: ['CONTENT_TYPE' => 'application/json'],
        content: '{"sku":"A-100","qty":1}',
    );
    $reordered = Request::create(
        '/orders?expand=items',
        'POST',
        server: ['CONTENT_TYPE' => 'application/json'],
        content: '{"qty":1,"sku":"A-100"}',
    );
    $newQuery = Request::create(
        '/orders?expand=customer',
        'POST',
        server: ['CONTENT_TYPE' => 'application/json'],
        content: '{"sku":"A-100","qty":1}',
    );
    $newContentType = Request::create(
        '/orders?expand=items',
        'POST',
        server: ['CONTENT_TYPE' => 'application/vnd.api+json'],
        content: '{"sku":"A-100","qty":1}',
    );
    $ambiguousPathAndQuery = Request::create(
        '/ordersexpand=?items',
        'POST',
        server: ['CONTENT_TYPE' => 'application/json'],
        content: '{"sku":"A-100","qty":1}',
    );

    expect($resolver->resolve($same))->toBe($resolver->resolve($original))
        ->and($resolver->resolve($reordered))->not->toBe($resolver->resolve($original))
        ->and($resolver->resolve($newQuery))->not->toBe($resolver->resolve($original))
        ->and($resolver->resolve($newContentType))->not->toBe($resolver->resolve($original))
        ->and($resolver->resolve($ambiguousPathAndQuery))->not->toBe($resolver->resolve($original));
});

it('scopes authenticated requests to the auth identifier', function (): void {
    $user = Mockery::mock(Authenticatable::class);
    $user->shouldReceive('getAuthIdentifier')->once()->andReturn(42);
    $request = Request::create('/orders', 'POST');
    $request->setUserResolver(fn (): Authenticatable => $user);

    expect((new UserOrSessionScopeResolver)->resolve($request)->value)->toBe('user:42');
});

it('scopes guest requests to the session identifier', function (): void {
    $session = new Store('test', new ArraySessionHandler(60));
    $sessionId = str_repeat('a', 40);
    $session->setId($sessionId);
    $request = Request::create('/orders', 'POST');
    $request->setLaravelSession($session);

    expect((new UserOrSessionScopeResolver)->resolve($request)->value)
        ->toBe('guest:'.$sessionId);
});

it('fails closed when a guest request has no session', function (): void {
    $request = Request::create('/orders', 'POST');

    expect(fn () => (new UserOrSessionScopeResolver)->resolve($request))
        ->toThrow(LogicException::class, 'Guest idempotency requires a session-backed request.');
});
