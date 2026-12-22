<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class CapacityWaitlistPromoted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $claimId,
        public string $poolKey,
        public string $optionValue,
        public int $quantity,
        public ?string $submissionId = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'claim_id' => $this->claimId,
            'pool_key' => $this->poolKey,
            'option_value' => $this->optionValue,
            'quantity' => $this->quantity,
            'submission_id' => $this->submissionId,
            'tenant_id' => $this->tenantId,
        ];
    }
}
