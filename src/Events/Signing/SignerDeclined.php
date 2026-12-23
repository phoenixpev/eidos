<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Signing;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SignerDeclined implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $envelopeId,
        public string $signerId,
        public string $role,
        public string $declinedAt,
        public bool $reasonProvided = false,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     envelope_id: string,
     *     signer_id: string,
     *     role: string,
     *     declined_at: string,
     *     reason_provided: bool,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'envelope_id' => $this->envelopeId,
            'signer_id' => $this->signerId,
            'role' => $this->role,
            'declined_at' => $this->declinedAt,
            'reason_provided' => $this->reasonProvided,
            'tenant_id' => $this->tenantId,
        ];
    }
}
