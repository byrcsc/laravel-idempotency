<?php

namespace Byrcsc\Idempotency;

use Byrcsc\Idempotency\Internal\ClaimOutcome;

final readonly class ClaimResult
{
    private function __construct(
        public Record $record,
        private ClaimOutcome $outcome,
    ) {}

    public static function claimed(Record $record): self
    {
        return new self($record, ClaimOutcome::Claimed);
    }

    public static function pending(Record $record): self
    {
        return new self($record, ClaimOutcome::Pending);
    }

    public static function completed(Record $record): self
    {
        return new self($record, ClaimOutcome::Completed);
    }

    public static function mismatch(Record $record): self
    {
        return new self($record, ClaimOutcome::Mismatch);
    }

    public static function takenOver(Record $record): self
    {
        return new self($record, ClaimOutcome::TakenOver);
    }

    public function wasClaimed(): bool
    {
        return $this->outcome === ClaimOutcome::Claimed || $this->wasTakenOver();
    }

    public function wasTakenOver(): bool
    {
        return $this->outcome === ClaimOutcome::TakenOver;
    }

    public function isPending(): bool
    {
        return $this->outcome === ClaimOutcome::Pending;
    }

    public function isCompleted(): bool
    {
        return $this->outcome === ClaimOutcome::Completed;
    }

    public function isMismatch(): bool
    {
        return $this->outcome === ClaimOutcome::Mismatch;
    }
}
