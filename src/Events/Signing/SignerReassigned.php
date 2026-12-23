<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Signing;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SignerReassigned implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $envelopeId,
        public string $signerId,
        public string $role,
        public string $oldEmailHash,
        public string $newEmailHash,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     envelope_id: string,
     *     signer_id: string,
     *     role: string,
     *     old_email_hash: string,
     *     new_email_hash: string,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'envelope_id' => $this->envelopeId,
            'signer_id' => $this->signerId,
            'role' => $this->role,
            'old_email_hash' => $this->oldEmailHash,
            'new_email_hash' => $this->newEmailHash,
            'tenant_id' => $this->tenantId,
        ];
    }
}
