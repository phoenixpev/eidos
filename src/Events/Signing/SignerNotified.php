<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Signing;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SignerNotified implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $envelopeId,
        public string $signerId,
        public string $role,
        public int $order,
        public string $notifiedAt,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     envelope_id: string,
     *     signer_id: string,
     *     role: string,
     *     order: int,
     *     notified_at: string,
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
            'notified_at' => $this->notifiedAt,
            'tenant_id' => $this->tenantId,
        ];
    }
}
