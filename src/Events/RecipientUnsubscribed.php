<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class RecipientUnsubscribed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $emailHash,
        public string $scope,
        public string $reason,
        public ?string $tenantId = null,
    ) {}

    /**
     * Return a redacted payload containing only the blind-indexed hash (zero plaintext email).
     *
     * @return array{
     *     email_hash: string,
     *     scope: string,
     *     reason: string,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'email_hash' => $this->emailHash,
            'scope' => $this->scope,
            'reason' => $this->reason,
            'tenant_id' => $this->tenantId,
        ];
    }
}
