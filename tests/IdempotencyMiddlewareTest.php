<?php

use Byrcsc\Idempotency\ClaimResult;
use Byrcsc\Idempotency\Contracts\IdempotencyStore;
use Byrcsc\Idempotency\Events\ConflictDetected;
use Byrcsc\Idempotency\Events\RequestCompleted;
use Byrcsc\Idempotency\Events\RequestFailed;
use Byrcsc\Idempotency\Events\RequestStarted;
use Byrcsc\Idempotency\Events\ResponseReplayed;
use Byrcsc\Idempotency\Record;
use Byrcsc\Idempotency\RecordState;
use Byrcsc\Idempotency\Scope;
use Byrcsc\Idempotency\StoredResponse;
use Byrcsc\Idempotency\Tests\Support\InvocationCounter;
use Byrcsc\Idempotency\Tests\Support\TestUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->actingAs(new TestUser(1));
});

it('passes through disabled methods and optional requests without a key', function (): void {
    $this->get('/orders', ['Idempotency-Key' => 'ignored'])->assertCreated();
    $this->post('/orders')->assertCreated();

    expect(app(InvocationCounter::class)->count)->toBe(2);
});

it('requires a key when the route uses the required parameter', function (): void {
    Event::fake(idempotencyEventClasses());
    $this->postJson('/required-orders')
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('status', 400);

    expect(app(InvocationCounter::class)->count)->toBe(0);
    assertNoIdempotencyEventsWereDispatched();
});

it('rejects empty and oversized keys', function (string $key): void {
    Event::fake(idempotencyEventClasses());
    $this->call('POST', '/orders', server: [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_IDEMPOTENCY_KEY' => $key,
    ])->assertStatus(400);

    expect(app(InvocationCounter::class)->count)->toBe(0);
    assertNoIdempotencyEventsWereDispatched();
})->with(['', str_repeat('k', 256)]);

it('measures key limits in UTF-8 characters and rejects malformed bytes', function (): void {
    $this->call('POST', '/orders', server: [
        'HTTP_IDEMPOTENCY_KEY' => str_repeat('é', 255),
    ])->assertCreated();
    $this->call('POST', '/orders', server: [
        'HTTP_IDEMPOTENCY_KEY' => "\xFF",
    ])->assertStatus(400);

    expect(app(InvocationCounter::class)->count)->toBe(1);
});

it('executes once and replays a completed response', function (): void {
    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_IDEMPOTENCY_KEY' => 'order-123',
    ];

    $first = $this->call('POST', '/orders', server: $server, content: '{"sku":"A-100"}');
    app(InvocationCounter::class)->body = 'must not execute';
    $replay = $this->call('POST', '/orders', server: $server, content: '{"sku":"A-100"}');

    $first->assertCreated()->assertSeeText('created')->assertHeader('X-Controller', 'executed');
    $replay->assertCreated()
        ->assertSeeText('created')
        ->assertHeader('X-Controller', 'executed')
        ->assertHeader('Idempotency-Replayed', 'true');
    expect(app(InvocationCounter::class)->count)->toBe(1);
});

it('replays a 4xx response without re-executing the controller', function (): void {
    Event::fake(idempotencyEventClasses());
    app(InvocationCounter::class)->status = 404;
    app(InvocationCounter::class)->body = 'missing';
    $server = ['HTTP_IDEMPOTENCY_KEY' => 'missing-order'];

    $this->call('POST', '/orders', server: $server)->assertNotFound();
    app(InvocationCounter::class)->body = 'must not execute';
    $this->call('POST', '/orders', server: $server)
        ->assertNotFound()
        ->assertSeeText('missing')
        ->assertHeader('Idempotency-Replayed', 'true');

    expect(app(InvocationCounter::class)->count)->toBe(1);
    Event::assertDispatchedTimes(RequestStarted::class, 1);
    Event::assertDispatchedTimes(RequestCompleted::class, 1);
    Event::assertDispatchedTimes(ResponseReplayed::class, 1);
});

it('releases a 5xx response so a retry executes again', function (): void {
    Event::fake();
    app(InvocationCounter::class)->status = 503;
    $server = ['HTTP_IDEMPOTENCY_KEY' => 'retryable-order'];

    $this->call('POST', '/orders', server: $server)->assertStatus(503);
    $this->call('POST', '/orders', server: $server)->assertStatus(503);

    expect(app(InvocationCounter::class)->count)->toBe(2);
    Event::assertDispatchedTimes(RequestStarted::class, 2);
    Event::assertDispatchedTimes(RequestFailed::class, 2);
    Event::assertNotDispatched(RequestCompleted::class);
});

it('releases redirects because they are outside the terminal allowlist', function (): void {
    Event::fake(idempotencyEventClasses());
    app(InvocationCounter::class)->status = 302;
    $server = ['HTTP_IDEMPOTENCY_KEY' => 'redirecting-order'];

    $this->call('POST', '/orders', server: $server)->assertRedirect();
    $this->call('POST', '/orders', server: $server)->assertRedirect();

    expect(app(InvocationCounter::class)->count)->toBe(2);
    Event::assertDispatchedTimes(RequestStarted::class, 2);
    Event::assertDispatchedTimes(RequestFailed::class, 2);
});

it('uses a configured replay callback instead of the default status boundary', function (): void {
    config()->set(
        'idempotency.replay_when',
        fn ($response): bool => $response->getStatusCode() === 503,
    );
    app(InvocationCounter::class)->status = 503;
    app(InvocationCounter::class)->body = 'temporarily stored';
    $server = ['HTTP_IDEMPOTENCY_KEY' => 'custom-boundary'];

    $this->call('POST', '/orders', server: $server)->assertStatus(503);
    app(InvocationCounter::class)->body = 'must not execute';
    $this->call('POST', '/orders', server: $server)
        ->assertStatus(503)
        ->assertSeeText('temporarily stored')
        ->assertHeader('Idempotency-Replayed', 'true');

    expect(app(InvocationCounter::class)->count)->toBe(1);
});

it('releases the key and rethrows an uncaught exception', function (): void {
    Event::fake();
    $this->withoutExceptionHandling();
    $server = ['HTTP_IDEMPOTENCY_KEY' => 'throwing-order'];

    try {
        $this->call('POST', '/throwing-orders', server: $server);
        $this->fail('The controller exception was not rethrown.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Controller failed.');
    }

    Event::assertDispatchedTimes(RequestStarted::class, 1);
    Event::assertDispatchedTimes(RequestFailed::class, 1);
});

it('releases the key when a request-started listener throws', function (): void {
    Event::listen(RequestStarted::class, function (): never {
        throw new RuntimeException('Listener failed.');
    });
    $this->withoutExceptionHandling();
    $server = ['HTTP_IDEMPOTENCY_KEY' => 'listener-failure'];

    try {
        $this->call('POST', '/orders', server: $server);
        $this->fail('The listener exception was not rethrown.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Listener failed.');
    }

    Event::forget(RequestStarted::class);
    $this->withExceptionHandling();
    $this->call('POST', '/orders', server: $server)->assertCreated();

    expect(app(InvocationCounter::class)->count)->toBe(1);
});

it('releases the key when storing a completed response throws', function (): void {
    $pending = pendingRecord();
    $store = Mockery::mock(IdempotencyStore::class);
    $store->shouldReceive('claim')->once()->andReturn(ClaimResult::claimed($pending));
    $store->shouldReceive('complete')->once()->andThrow(new RuntimeException('Storage failed.'));
    $store->shouldReceive('release')->once()->with($pending);
    app()->instance(IdempotencyStore::class, $store);
    $this->withoutExceptionHandling();

    expect(fn () => $this->call('POST', '/orders', server: [
        'HTTP_IDEMPOTENCY_KEY' => 'storage-failure',
    ]))->toThrow(RuntimeException::class, 'Storage failed.');
});

it('returns a conflict before replay when the fingerprint changes', function (): void {
    Event::fake();
    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_IDEMPOTENCY_KEY' => 'conflicting-order',
    ];

    $this->call('POST', '/orders', server: $server, content: '{"quantity":1}')->assertCreated();
    $this->call('POST', '/orders', server: $server, content: '{"quantity":2}')
        ->assertStatus(422)
        ->assertJsonPath('title', 'Idempotency conflict');

    expect(app(InvocationCounter::class)->count)->toBe(1);
    Event::assertDispatchedTimes(ConflictDetected::class, 1);
    Event::assertNotDispatched(ResponseReplayed::class);
});

it('returns a conflict for a mismatched pending record without waiting', function (): void {
    Event::fake(idempotencyEventClasses());
    config()->set('idempotency.on_in_progress', 'wait');
    $store = Mockery::mock(IdempotencyStore::class);
    $store->shouldReceive('claim')->once()->andReturn(ClaimResult::mismatch(pendingRecord()));
    app()->instance(IdempotencyStore::class, $store);

    $this->call('POST', '/orders', server: [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_IDEMPOTENCY_KEY' => 'pending-order',
    ])->assertStatus(422)->assertJsonPath('title', 'Idempotency conflict');

    expect(app(InvocationCounter::class)->count)->toBe(0);
    Event::assertDispatchedTimes(ConflictDetected::class, 1);
});

it('rejects an in-progress duplicate with retry-after', function (): void {
    Event::fake(idempotencyEventClasses());
    $pending = pendingRecord();
    $store = Mockery::mock(IdempotencyStore::class);
    $store->shouldReceive('claim')->once()->andReturn(ClaimResult::pending($pending));
    app()->instance(IdempotencyStore::class, $store);

    $this->call('POST', '/orders', server: [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_IDEMPOTENCY_KEY' => 'pending-order',
    ])->assertStatus(409)->assertHeader('Retry-After');

    expect(app(InvocationCounter::class)->count)->toBe(0);
    assertNoIdempotencyEventsWereDispatched();
});

it('waits for an in-progress request and replays when it completes', function (): void {
    Event::fake(idempotencyEventClasses());
    config()->set('idempotency.on_in_progress', 'wait');
    config()->set('idempotency.wait.timeout', 1);
    config()->set('idempotency.wait.poll_interval_ms', 1);
    $pending = pendingRecord();
    $completed = completedRecord();
    $store = Mockery::mock(IdempotencyStore::class);
    $store->shouldReceive('claim')
        ->twice()
        ->andReturn(ClaimResult::pending($pending), ClaimResult::completed($completed));
    app()->instance(IdempotencyStore::class, $store);

    $this->call('POST', '/orders', server: [
        'HTTP_IDEMPOTENCY_KEY' => 'pending-order',
    ])->assertCreated()->assertSeeText('waited')->assertHeader('Idempotency-Replayed', 'true');

    expect(app(InvocationCounter::class)->count)->toBe(0);
    Event::assertDispatchedTimes(ResponseReplayed::class, 1);
});

it('does not execute when a wait poll takes over an expired claim', function (): void {
    Event::fake(idempotencyEventClasses());
    config()->set('idempotency.on_in_progress', 'wait');
    config()->set('idempotency.wait.timeout', 1);
    config()->set('idempotency.wait.poll_interval_ms', 1);
    $pending = pendingRecord();
    $store = Mockery::mock(IdempotencyStore::class);
    $store->shouldReceive('claim')
        ->twice()
        ->andReturn(ClaimResult::pending($pending), ClaimResult::takenOver($pending));
    $store->shouldReceive('release')->once()->with($pending);
    app()->instance(IdempotencyStore::class, $store);

    $this->call('POST', '/orders', server: [
        'HTTP_IDEMPOTENCY_KEY' => 'pending-order',
    ])->assertStatus(409);

    expect(app(InvocationCounter::class)->count)->toBe(0);
    assertNoIdempotencyEventsWereDispatched();
});

it('returns an in-progress response when wait mode times out', function (): void {
    Event::fake(idempotencyEventClasses());
    config()->set('idempotency.on_in_progress', 'wait');
    config()->set('idempotency.wait.timeout', 0);
    $store = Mockery::mock(IdempotencyStore::class);
    $store->shouldReceive('claim')->once()->andReturn(ClaimResult::pending(pendingRecord()));
    app()->instance(IdempotencyStore::class, $store);

    $this->call('POST', '/orders', server: [
        'HTTP_IDEMPOTENCY_KEY' => 'pending-order',
    ])->assertStatus(409)->assertHeader('Retry-After');
    assertNoIdempotencyEventsWereDispatched();
});

it('does not sleep beyond a shorter wait timeout', function (): void {
    config()->set('idempotency.on_in_progress', 'wait');
    config()->set('idempotency.wait.timeout', 0.01);
    config()->set('idempotency.wait.poll_interval_ms', 500);
    $store = Mockery::mock(IdempotencyStore::class);
    $store->shouldReceive('claim')->atLeast()->once()->andReturn(ClaimResult::pending(pendingRecord()));
    app()->instance(IdempotencyStore::class, $store);
    $startedAt = microtime(true);

    $this->call('POST', '/orders', server: [
        'HTTP_IDEMPOTENCY_KEY' => 'pending-order',
    ])->assertStatus(409);

    expect(microtime(true) - $startedAt)->toBeLessThan(0.2);
});

it('fires every lifecycle event exactly once for complete replay and failure', function (): void {
    Event::fake();
    $server = ['HTTP_IDEMPOTENCY_KEY' => 'event-order'];

    $this->call('POST', '/orders', server: $server)->assertCreated();
    $this->call('POST', '/orders', server: $server)->assertCreated();

    Event::assertDispatchedTimes(RequestStarted::class, 1);
    Event::assertDispatchedTimes(RequestCompleted::class, 1);
    Event::assertDispatched(
        RequestCompleted::class,
        fn (RequestCompleted $event): bool => $event->record->isCompleted()
            && $event->record->responseStatus() === 201,
    );
    Event::assertDispatchedTimes(ResponseReplayed::class, 1);
    Event::assertNotDispatched(RequestFailed::class);
});

it('isolates the same key between authenticated users', function (): void {
    $server = ['HTTP_IDEMPOTENCY_KEY' => 'shared-key'];
    app(InvocationCounter::class)->body = 'user-one';
    $this->call('POST', '/orders', server: $server)->assertSeeText('user-one');

    $this->actingAs(new TestUser(2));
    app(InvocationCounter::class)->body = 'user-two';
    $this->call('POST', '/orders', server: $server)->assertSeeText('user-two');

    $this->actingAs(new TestUser(1));
    $this->call('POST', '/orders', server: $server)
        ->assertSeeText('user-one')
        ->assertHeader('Idempotency-Replayed', 'true');
    expect(app(InvocationCounter::class)->count)->toBe(2);
});

it('isolates authenticated and guest requests using the same key', function (): void {
    $server = ['HTTP_IDEMPOTENCY_KEY' => 'shared-key'];
    app(InvocationCounter::class)->body = 'user';
    $this->call('POST', '/orders', server: $server)->assertSeeText('user');

    Auth::forgetGuards();
    app(InvocationCounter::class)->body = 'guest';
    $this->call('POST', '/orders', server: $server)->assertSeeText('guest');

    expect(app(InvocationCounter::class)->count)->toBe(2);
});

it('isolates the same key between guest sessions', function (): void {
    Auth::forgetGuards();
    $cookie = config('session.cookie');
    expect($cookie)->toBeString();
    $server = ['HTTP_IDEMPOTENCY_KEY' => 'guest-shared-key'];

    app(InvocationCounter::class)->body = 'guest-one';
    $this->call(
        'POST',
        '/orders',
        cookies: [$cookie => str_repeat('a', 40)],
        server: $server,
    )->assertSeeText('guest-one');

    app(InvocationCounter::class)->body = 'guest-two';
    $this->call(
        'POST',
        '/orders',
        cookies: [$cookie => str_repeat('b', 40)],
        server: $server,
    )->assertSeeText('guest-two');

    $this->call(
        'POST',
        '/orders',
        cookies: [$cookie => str_repeat('a', 40)],
        server: $server,
    )
        ->assertSeeText('guest-one')
        ->assertHeader('Idempotency-Replayed', 'true');
    expect(app(InvocationCounter::class)->count)->toBe(2);
});

function pendingRecord(): Record
{
    $now = CarbonImmutable::now();

    return new Record(
        id: 1,
        key: 'pending-order',
        scope: new Scope('user:1'),
        fingerprint: hash('sha256', 'request'),
        state: RecordState::Pending,
        response: null,
        createdAt: $now,
        updatedAt: $now,
        expiresAt: $now->addSeconds(30),
    );
}

function completedRecord(): Record
{
    $pending = pendingRecord();

    return new Record(
        id: $pending->id,
        key: $pending->key,
        scope: $pending->scope,
        fingerprint: $pending->fingerprint,
        state: RecordState::Completed,
        response: new StoredResponse(201, ['X-Wait' => ['complete']], 'waited'),
        createdAt: $pending->createdAt,
        updatedAt: $pending->updatedAt,
        expiresAt: $pending->expiresAt,
    );
}

/** @return list<class-string> */
function idempotencyEventClasses(): array
{
    return [
        RequestStarted::class,
        RequestCompleted::class,
        ResponseReplayed::class,
        ConflictDetected::class,
        RequestFailed::class,
    ];
}

function assertNoIdempotencyEventsWereDispatched(): void
{
    foreach (idempotencyEventClasses() as $event) {
        Event::assertNotDispatched($event);
    }
}
