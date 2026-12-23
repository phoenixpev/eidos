<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Signing;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SignerSigned implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $envelopeId,
        public string $signerId,
        public string $role,
        public int $order,
        public string $signedAt,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     envelope_id: string,
     *     signer_id: string,
     *     role: string,
     *     order: int,
     *     signed_at: string,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'envelope_id' => $this->envelopeId,
            'signer_id' => $this->signerId,
            'role' => $this->role,
            'order' => $this->order,
            'signed_at' => $this->signedAt,
            'tenant_id' => $this->tenantId,
        ];
    }
}
