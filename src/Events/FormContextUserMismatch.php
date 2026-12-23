<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class FormContextUserMismatch implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public int|string|null $tenantId,
        public string $originalAuthHash,
        public ?string $currentAuthHash = null,
    ) {}

    /**
     * Return a redacted event payload containing auth hashes only.
     *
     * @return array{
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     original_auth_hash: string,
     *     current_auth_hash: ?string,
     * }
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'original_auth_hash' => $this->originalAuthHash,
            'current_auth_hash' => $this->currentAuthHash,
        ];
    }
}
