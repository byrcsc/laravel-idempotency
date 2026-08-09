<?php

namespace Byrcsc\Idempotency;

use Byrcsc\Idempotency\Contracts\IdempotencyStore;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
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
    }
}
