<?php

namespace Byrcsc\Idempotency;

use Byrcsc\Idempotency\Contracts\IdempotencyStore;
use Byrcsc\Idempotency\Contracts\ResolvesFingerprint;
use Byrcsc\Idempotency\Contracts\ResolvesKey;
use Byrcsc\Idempotency\Contracts\ResolvesScope;
use Byrcsc\Idempotency\Resolvers\HeaderKeyResolver;
use Byrcsc\Idempotency\Resolvers\RequestFingerprintResolver;
use Byrcsc\Idempotency\Resolvers\UserOrSessionScopeResolver;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class IdempotencyServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-idempotency')
            ->hasConfigFile('idempotency')
            ->hasMigration('create_idempotency_records_table');
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(DatabaseStore::class, function (Application $app): DatabaseStore {
            /** @var DatabaseManager $database */
            $database = $app->make('db');
            $connection = config('idempotency.storage.database.connection');

            return new DatabaseStore($database->connection(is_string($connection) ? $connection : null));
        });

        $this->app->alias(DatabaseStore::class, IdempotencyStore::class);

        $this->app->bind(ResolvesKey::class, $this->resolverClass(
            'key',
            HeaderKeyResolver::class,
            ResolvesKey::class,
        ));
        $this->app->bind(ResolvesFingerprint::class, $this->resolverClass(
            'fingerprint',
            RequestFingerprintResolver::class,
            ResolvesFingerprint::class,
        ));
        $this->app->bind(ResolvesScope::class, $this->resolverClass(
            'scope',
            UserOrSessionScopeResolver::class,
            ResolvesScope::class,
        ));
    }

    public function packageBooted(): void
    {
        $methods = config('idempotency.methods', []);

        if (! is_array($methods)) {
            throw new InvalidArgumentException('Idempotency methods must be an array.');
        }

        foreach ($methods as $method) {
            if (! is_string($method)) {
                throw new InvalidArgumentException('Every idempotency method must be a string.');
            }

            $method = strtoupper($method);

            if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
                throw new InvalidArgumentException(
                    "HTTP method [{$method}] cannot use idempotency middleware.",
                );
            }
        }

        $maxLength = config('idempotency.key.max_length', 255);

        if (! is_int($maxLength) || $maxLength < 1) {
            throw new InvalidArgumentException('Idempotency key max length must be a positive integer.');
        }

        if ($maxLength > 255) {
            throw new InvalidArgumentException('Idempotency key max length cannot exceed 255.');
        }

        $replayWhen = config('idempotency.replay_when');

        if ($replayWhen !== null && ! is_callable($replayWhen)) {
            throw new InvalidArgumentException('Idempotency replay_when must be callable.');
        }

        $this->resolverClass('key', HeaderKeyResolver::class, ResolvesKey::class);
        $this->resolverClass(
            'fingerprint',
            RequestFingerprintResolver::class,
            ResolvesFingerprint::class,
        );
        $this->resolverClass('scope', UserOrSessionScopeResolver::class, ResolvesScope::class);

        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('idempotency', IdempotencyMiddleware::class);
    }

    /**
     * @param  class-string  $default
     * @param  class-string  $contract
     * @return class-string
     */
    private function resolverClass(string $name, string $default, string $contract): string
    {
        $configured = config("idempotency.resolvers.{$name}");
        $resolver = $configured ?? $default;

        if (! is_string($resolver) || ! class_exists($resolver) || ! is_a($resolver, $contract, true)) {
            throw new InvalidArgumentException(
                "The configured {$name} resolver must implement [{$contract}].",
            );
        }

        return $resolver;
    }
}
