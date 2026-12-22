<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

final readonly class IdempotencyClaim
{
    private function __construct(
        public IdempotencyClaimStatus $status,
        public ?StoredResponse $response = null,
        public ?string $submissionId = null,
    ) {}

    public static function claimed(): self
    {
        return new self(IdempotencyClaimStatus::Claimed);
    }

    public static function completed(StoredResponse $response, ?string $submissionId = null): self
    {
        return new self(
            status: IdempotencyClaimStatus::Completed,
            response: $response,
            submissionId: $submissionId ?? $response->submissionId,
        );
    }

    public static function inProgress(): self
    {
        return new self(IdempotencyClaimStatus::InProgress);
    }

    public static function mismatch(): self
    {
        return new self(IdempotencyClaimStatus::Mismatch);
    }

    public function isClaimed(): bool
    {
        return $this->status === IdempotencyClaimStatus::Claimed;
    }

    public function isCompleted(): bool
    {
        return $this->status === IdempotencyClaimStatus::Completed;
    }

    public function isInProgress(): bool
    {
        return $this->status === IdempotencyClaimStatus::InProgress;
    }

    public function isMismatch(): bool
    {
        return $this->status === IdempotencyClaimStatus::Mismatch;
    }
}
