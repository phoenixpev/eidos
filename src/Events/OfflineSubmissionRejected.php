<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class OfflineSubmissionRejected implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public string $errorCode,
        public string $ownerKeyHash,
        public int|string|null $tenantId = null,
        public ?int $httpStatus = null,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'error_code' => $this->errorCode,
            'owner_key_hash' => $this->ownerKeyHash,
            'tenant_id' => $this->tenantId !== null ? (string) $this->tenantId : null,
            'http_status' => $this->httpStatus,
        ];
    }
}
