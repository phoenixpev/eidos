<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

final readonly class CapacityClaim
{
    public function __construct(
        public string $id,
        public string $poolKey,
        public string $optionValue,
        public string $status,
        public int $quantity,
        public string $claimantType,
        public string $claimantRef,
        public ?string $submissionId = null,
        public ?string $holdToken = null,
        public ?string $expiresAt = null,
        public ?int $waitlistPosition = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'poolKey' => $this->poolKey,
            'optionValue' => $this->optionValue,
            'status' => $this->status,
            'quantity' => $this->quantity,
            'submissionId' => $this->submissionId,
            'expiresAt' => $this->expiresAt,
            'waitlistPosition' => $this->waitlistPosition,
        ];
    }
}
