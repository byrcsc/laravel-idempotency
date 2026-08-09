# Laravel Idempotency

[![Latest Version on Packagist](https://img.shields.io/packagist/v/byrcsc/laravel-idempotency.svg?style=flat-square)](https://packagist.org/packages/byrcsc/laravel-idempotency)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/byrcsc/laravel-idempotency/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/byrcsc/laravel-idempotency/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub PHPStan Action Status](https://img.shields.io/github/actions/workflow/status/byrcsc/laravel-idempotency/phpstan.yml?branch=main&label=phpstan&style=flat-square)](https://github.com/byrcsc/laravel-idempotency/actions?query=workflow%3APHPStan+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/byrcsc/laravel-idempotency.svg?style=flat-square)](https://packagist.org/packages/byrcsc/laravel-idempotency)

Make retried HTTP requests safe. A client sends an `Idempotency-Key` header,
the middleware guarantees the request executes once, and every retry receives
the original response, byte for byte, no matter how many times it arrives or
how many workers it races.

Your controllers stay unchanged and your routes decide their own rules. You
choose which methods participate, how requests are fingerprinted, how keys are
scoped to users and tenants, and where records are stored. Two drivers ship
with the package, and the storage contract is public so you can bring your
own.

| Laravel | Tested PHP versions |
|---|---|
| 12.x | 8.3, 8.4 |
| 13.x | 8.3, 8.4 |

## Installation

```bash
composer require byrcsc/laravel-idempotency
```

Publish the config and the migration, then migrate:

```bash
php artisan vendor:publish --tag="idempotency-config"
php artisan vendor:publish --tag="idempotency-migrations"
php artisan migrate
```

The migration is only needed for the default `database` driver. The `cache`
driver needs no tables.

## What a record is

The package introduces one noun: the **record**. A record is the stored
lifecycle of one idempotency key within one scope, usually one user. It is
created the instant a key is first claimed and moves through three states:

- **Pending.** The original request is still executing. Duplicates arriving
  now receive `409 Conflict` with a `Retry-After` header.
- **Completed.** The request finished with a `2xx` or `4xx` response. The
  response is stored, and every retry replays it verbatim with an
  `Idempotency-Replayed: true` header.
- **Released.** The request returned outside `2xx`/`4xx` or threw an exception.
  The key is freed so the client's retry executes again for real.

A retry that reuses a key with a different payload never replays. It receives
`422 Unprocessable Entity`, because a key must always mean one request. The
semantics follow the IETF `Idempotency-Key` header draft.

## Quick start

Add the middleware to any route that must not run twice:

```php
Route::post('/orders', StoreOrderController::class)
    ->middleware('idempotency');
```

The client sends a unique key per logical request and reuses it on retry:

```bash
curl -X POST https://example.test/orders \
  -H "Idempotency-Key: order-7f3a-attempt" \
  -H "Content-Type: application/json" \
  -d '{"sku": "A-100", "qty": 1}'
```

The first request executes normally. Sending it again returns the identical
status, headers, and body, plus `Idempotency-Replayed: true`, without your
controller running a second time.

Requests without the header pass through untouched, so rollout is safe. To
reject them instead, require the key per route:

```php
Route::post('/orders', StoreOrderController::class)
    ->middleware('idempotency:required');
```

## How a request flows

```
request with Idempotency-Key
  ├─ new key ─────────────► execute ─► 2xx/4xx? store and complete
  │                                    other/exception? release the key
  ├─ same key, in flight ─► 409 Conflict + Retry-After
  ├─ same key, completed ─► replay stored response
  └─ same key, new body ──► 422 Unprocessable Entity
```

Failures never poison a key. When a request throws or returns outside `2xx` and
`4xx`, the record is released immediately and the next attempt starts fresh. A
worker that dies mid-request cannot brick a key either: a record stuck in
`pending` longer than `pending_ttl` (30 seconds by default) is treated as
crashed and the next attempt takes over.

If you prefer duplicates to wait for the original instead of receiving `409`,
switch `on_in_progress` to `wait`. The duplicate polls until the original
completes, then replays it. Waiting occupies a worker for its duration, so
the timeout is hard-capped at 10 seconds and the default stays `reject`.

## Configuration

The published `config/idempotency.php` covers, among others:

- `methods`: which HTTP methods participate. Defaults to `POST` and `PATCH`.
  `PUT` and `DELETE` may be added. `GET`, `HEAD`, and `OPTIONS` are rejected
  at boot.
- `ttl`: how long completed records replay. Defaults to 24 hours.
- `pending_ttl`: how long a pending claim survives a crashed worker.
- `on_in_progress`: `reject` (default) or `wait`.
- `replay_when`: optional response callback overriding which status classes
  complete a record. The default completes `2xx` and `4xx` responses.
- `response.max_body_size`: responses larger than this (1 MiB by default)
  complete the key but are not stored for replay.
- `response.encrypt`: encrypt stored response bodies at rest. Off by
  default; see [SECURITY.md](SECURITY.md) before deciding.
- `response.strip_headers`: headers never replayed. Defaults to
  `Set-Cookie`.

Three resolvers are replaceable with your own classes when the defaults do
not fit:

- **Key resolver**: where the key comes from. Default: the
  `Idempotency-Key` header, treated as an opaque string of 1 to 255
  characters.
- **Fingerprint resolver**: what makes two requests "the same request".
  Default: a SHA-256 of the length-prefixed method, path, query string,
  `Content-Type`, and raw body bytes. No other headers, so volatile headers
  cannot cause false conflicts.
- **Scope resolver**: who a key belongs to. Default: the authenticated user
  ID, or the session ID for guests.

## Storage

Two drivers ship with the package:

- **`database`** (default): a table with a unique index. The claim is an
  insert that either succeeds or collides, so the once-only guarantee is
  enforced by the database itself. Records are visible and queryable, which
  helps in production.
- **`cache`**: built on Laravel's atomic locks, for teams that prefer Redis
  and need no table. The driver refuses to boot on a cache store without
  atomic lock support rather than degrading silently.

Custom backends implement one contract:

```php
interface IdempotencyStore
{
    public function claim(Scope $scope, string $key, string $fingerprint): ClaimResult;
    public function complete(Record $record, StoredResponse $response): void;
    public function release(Record $record): void;
    public function prune(): int;
}
```

`claim()` must be atomic. Everything else in the package is a state machine
over its result, so a correct `claim()` is a correct driver.

## Scoping and security

Records are scoped to the authenticated user by default, and this is a
security boundary, not a convenience. Stored responses are replayed verbatim,
so under a global scope any caller who reuses another caller's key would be
served that caller's response body. Widening the scope is possible through
config, and the tradeoff is documented in [SECURITY.md](SECURITY.md).

Stored bodies live in your cache or database for the full `ttl`. If your
responses carry sensitive data, enable `response.encrypt`.

## Events

Every event carries the same `Record` value object plus the request, so
listeners learn one shape:

| Event | Fired when |
|---|---|
| `RequestStarted` | A key is claimed and the request begins executing |
| `RequestCompleted` | The response is stored and the record completed |
| `ResponseReplayed` | A retry is served the stored response |
| `ConflictDetected` | A key is reused with a different fingerprint |
| `RequestFailed` | The request failed and the key was released |

## Pruning

Cache records expire on their own. Database records are pruned two ways, and
either alone is enough:

- The `IdempotencyRecord` model is mass-prunable, so if you already schedule
  `model:prune`, expired records are covered.
- `php artisan idempotency:prune` works through the storage contract, so it
  also prunes custom drivers.

## Out of scope

Things this package will never do, so you can pick something else early:

- **Queue and job idempotency.** This package guards the HTTP boundary.
- **Webhook deduplication.** The most-requested neighbour, and a different
  problem: with webhooks the sender controls the key, or no key exists and
  you must derive one from a payload you do not control. That is a different
  trust model with different failure modes, and bolting it on here would
  compromise both. It deserves its own package.
- **Payment-provider integrations.** Use the provider's own idempotency
  support alongside this package.
- **Outbound API idempotency.** Generating keys for requests you send is a
  client concern.
- **Cross-service idempotency.** One key coordinated across multiple
  applications needs shared infrastructure this package does not assume.
- **Distributed transactions or exactly-once delivery guarantees.**
- **Replaying streamed or binary responses.** These have no capturable body.
  They complete the key but are never stored. This is permanent.
- **Response re-validation.** Replays are verbatim, never refreshed.
- **Rate limiting, dashboards, or UI.**
- **Client-side key generation helpers.** The docs show patterns; there is
  no JS library.

## Versioning

The package follows [semantic versioning](https://semver.org/spec/v2.0.0.html).

- Upgrading within `1.x` is safe. Nothing you use will break.
- Only a new major version, like `2.0.0`, can break your code.
- If the README or the documentation describes it, it is safe to build on.
  If they don't, treat it as internal and expect it to change.

Bug fixes go into the newest version only. To get a fix, upgrade to it.

## Questions and issues

- **Stuck, or have an idea?** Start a
  [discussion](https://github.com/byrcsc/laravel-idempotency/discussions). Usage questions
  and feature ideas both live there.
- **Found a bug you can reproduce?**
  [Open an issue](https://github.com/byrcsc/laravel-idempotency/issues). A failing test is
  the fastest way to a fix, and a short reproduction is the next best thing.
- **Found a security problem?** Please don't open a public issue. See
  [SECURITY.md](SECURITY.md) for how to report it privately.
- **Planning a pull request?** [CONTRIBUTING.md](CONTRIBUTING.md) covers the
  setup and the three checks it needs to pass.

This package is maintained by one person, so replies can take a while.
Everything gets read.

## License

MIT. See [LICENSE.md](LICENSE.md). Changelog in [CHANGELOG.md](CHANGELOG.md).
