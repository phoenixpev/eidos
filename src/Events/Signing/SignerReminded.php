<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Signing;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SignerReminded implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $envelopeId,
        public string $signerId,
        public string $role,
        public int $reminderCount,
        public string $remindedAt,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     envelope_id: string,
     *     signer_id: string,
     *     role: string,
     *     reminder_count: int,
     *     reminded_at: string,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'envelope_id' => $this->envelopeId,
            'signer_id' => $this->signerId,
            'role' => $this->role,
            'reminder_count' => $this->reminderCount,
            'reminded_at' => $this->remindedAt,
            'tenant_id' => $this->tenantId,
        ];
    }
}
