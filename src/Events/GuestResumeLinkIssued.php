<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class GuestResumeLinkIssued implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $resumeId,
        public string $formKey,
        public int $sendsCount,
        public string $expiresAt,
        public ?string $tenantId = null,
    ) {}

    /**
     * Return a redacted, zero-PII/zero-token payload safe for logs and telemetry.
     *
     * @return array{
     *     resume_id: string,
     *     form_key: string,
     *     tenant_id: string|null,
     *     sends_count: int,
     *     expires_at: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'resume_id' => $this->resumeId,
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'sends_count' => $this->sendsCount,
            'expires_at' => $this->expiresAt,
        ];
    }
}
