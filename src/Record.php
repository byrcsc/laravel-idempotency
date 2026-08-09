<?php

namespace Byrcsc\Idempotency;

use DateTimeImmutable;

final readonly class Record
{
    public function __construct(
        public int|string $id,
        public string $key,
        public Scope $scope,
        public string $fingerprint,
        public RecordState $state,
        public ?StoredResponse $response,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public DateTimeImmutable $expiresAt,
    ) {}

    public function isPending(): bool
    {
        return $this->state === RecordState::Pending;
    }

    public function isCompleted(): bool
    {
        return $this->state === RecordState::Completed;
    }

    public function responseStatus(): ?int
    {
        return $this->response?->status;
    }

    public function asCompleted(
        StoredResponse $response,
        DateTimeImmutable $completedAt,
        DateTimeImmutable $expiresAt,
    ): self {
        return new self(
            id: $this->id,
            key: $this->key,
            scope: $this->scope,
            fingerprint: $this->fingerprint,
            state: RecordState::Completed,
            response: $response,
            createdAt: $this->createdAt,
            updatedAt: $completedAt,
            expiresAt: $expiresAt,
        );
    }
}
