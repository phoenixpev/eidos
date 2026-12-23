<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Observability;

final readonly class HeadlessTokenRejected
{
    /**
     * Emitted when a headless request fails authentication, ability, attestation, or context token verification.
     * Never includes raw token secrets.
     */
    public function __construct(
        public string $formKey,
        public string $reason,
        public ?string $tokenId = null,
    ) {}
}
