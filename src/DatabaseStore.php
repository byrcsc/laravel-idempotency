<?php

namespace Byrcsc\Idempotency;

use Byrcsc\Idempotency\Contracts\IdempotencyStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use stdClass;

final class DatabaseStore implements IdempotencyStore
{
    public function __construct(private readonly ConnectionInterface $connection) {}

    public function claim(Scope $scope, string $key, string $fingerprint): ClaimResult
    {
        while (true) {
            $now = CarbonImmutable::now();

            try {
                $id = $this->query()->insertGetId([
                    'scope' => $scope->value,
                    'key' => $key,
                    'fingerprint' => $fingerprint,
                    'state' => RecordState::Pending->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'expires_at' => $now->addSeconds($this->pendingTtl()),
                ]);

                return ClaimResult::claimed($this->findById($id));
            } catch (UniqueConstraintViolationException) {
                $record = $this->findByScopeAndKey($scope, $key);

                if ($record === null) {
                    continue;
                }

                $result = $this->classifyExisting($record, $fingerprint, $now);

                if ($result !== null) {
                    return $result;
                }
            }
        }
    }

    public function complete(Record $record, StoredResponse $response): void
    {
        $now = CarbonImmutable::now();

        $this->ownedPendingRecord($record)->update([
            'state' => RecordState::Completed->value,
            'response_status' => $response->status,
            'response_headers' => json_encode($response->headers, JSON_THROW_ON_ERROR),
            'response_body' => $response->body,
            'updated_at' => $now,
            'expires_at' => $now->addSeconds($this->ttl()),
        ]);
    }

    public function release(Record $record): void
    {
        $this->ownedPendingRecord($record)->delete();
    }

    public function prune(): int
    {
        return $this->query()
            ->where('expires_at', '<=', CarbonImmutable::now())
            ->delete();
    }

    private function classifyExisting(
        Record $record,
        string $fingerprint,
        CarbonImmutable $now,
    ): ?ClaimResult {
        if ($record->fingerprint !== $fingerprint) {
            return ClaimResult::mismatch($record);
        }

        if ($record->isPending() && $record->expiresAt <= $now) {
            $updated = $this->query()
                ->where('id', $record->id)
                ->where('state', RecordState::Pending->value)
                ->where('fingerprint', $fingerprint)
                ->where('expires_at', '<=', $now)
                ->update([
                    'created_at' => $now,
                    'updated_at' => $now,
                    'expires_at' => $now->addSeconds($this->pendingTtl()),
                ]);

            if ($updated === 1) {
                return ClaimResult::takenOver($this->findById($record->id));
            }

            $record = $this->findByScopeAndKey($record->scope, $record->key);

            if ($record === null) {
                return null;
            }

            if ($record->fingerprint !== $fingerprint) {
                return ClaimResult::mismatch($record);
            }
        }

        return $record->isPending()
            ? ClaimResult::pending($record)
            : ClaimResult::completed($record);
    }

    private function findById(int|string $id): Record
    {
        /** @var stdClass|null $row */
        $row = $this->query()->where('id', $id)->first();

        if ($row === null) {
            throw new LogicException('The claimed idempotency record no longer exists.');
        }

        return $this->toRecord($row);
    }

    private function findByScopeAndKey(Scope $scope, string $key): ?Record
    {
        /** @var stdClass|null $row */
        $row = $this->query()
            ->where('scope', $scope->value)
            ->where('key', $key)
            ->first();

        return $row === null ? null : $this->toRecord($row);
    }

    private function toRecord(stdClass $row): Record
    {
        $id = $this->recordId($row->id);
        $key = $this->stringColumn($row->key, 'key');
        $scope = $this->stringColumn($row->scope, 'scope');
        $fingerprint = $this->stringColumn($row->fingerprint, 'fingerprint');
        $state = $this->stringColumn($row->state, 'state');
        $responseStatus = $this->nullableIntegerColumn($row->response_status, 'response_status');
        $responseHeaders = $this->nullableStringColumn($row->response_headers, 'response_headers');
        $responseBody = $this->nullableStringColumn($row->response_body, 'response_body');
        $createdAt = $this->stringColumn($row->created_at, 'created_at');
        $updatedAt = $this->stringColumn($row->updated_at, 'updated_at');
        $expiresAt = $this->stringColumn($row->expires_at, 'expires_at');

        /** @var array<string, list<string>>|null $headers */
        $headers = $responseHeaders === null
            ? null
            : json_decode($responseHeaders, true, flags: JSON_THROW_ON_ERROR);
        $response = $responseStatus === null
            ? null
            : new StoredResponse($responseStatus, $headers ?? [], $responseBody ?? '');

        return new Record(
            id: $id,
            key: $key,
            scope: new Scope($scope),
            fingerprint: $fingerprint,
            state: RecordState::from($state),
            response: $response,
            createdAt: new CarbonImmutable($createdAt),
            updatedAt: new CarbonImmutable($updatedAt),
            expiresAt: new CarbonImmutable($expiresAt),
        );
    }

    private function query(): Builder
    {
        return $this->connection->table($this->table());
    }

    private function table(): string
    {
        $table = config('idempotency.storage.database.table', 'idempotency_records');

        if (! is_string($table) || $table === '') {
            throw new LogicException('The idempotency database table must be a non-empty string.');
        }

        return $table;
    }

    private function pendingTtl(): int
    {
        $ttl = config('idempotency.pending_ttl', 30);

        if (! is_int($ttl)) {
            throw new LogicException('The idempotency pending TTL must be an integer.');
        }

        return $ttl;
    }

    private function ttl(): int
    {
        $ttl = config('idempotency.ttl', 86400);

        if (! is_int($ttl)) {
            throw new LogicException('The idempotency TTL must be an integer.');
        }

        return $ttl;
    }

    private function ownedPendingRecord(Record $record): Builder
    {
        return $this->query()
            ->where('id', $record->id)
            ->where('state', RecordState::Pending->value)
            ->where('fingerprint', $record->fingerprint)
            ->where('updated_at', $record->updatedAt);
    }

    private function recordId(mixed $value): int|string
    {
        if (! is_int($value) && ! is_string($value)) {
            throw new LogicException('The idempotency record [id] column is invalid.');
        }

        return $value;
    }

    private function stringColumn(mixed $value, string $column): string
    {
        if (! is_string($value)) {
            throw new LogicException("The idempotency record [{$column}] column is invalid.");
        }

        return $value;
    }

    private function nullableStringColumn(mixed $value, string $column): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw new LogicException("The idempotency record [{$column}] column is invalid.");
        }

        return $value;
    }

    private function nullableIntegerColumn(mixed $value, string $column): ?int
    {
        if ($value === null || is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new LogicException("The idempotency record [{$column}] column is invalid.");
    }
}
