<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class GuestResumeConsumed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $resumeId,
        public string $formKey,
        public int $bindingVersion,
        public ?string $tenantId = null,
    ) {}

    /**
     * Return a redacted, zero-PII/zero-token payload safe for logs and telemetry.
     *
     * @return array{
     *     resume_id: string,
     *     form_key: string,
     *     tenant_id: string|null,
     *     binding_version: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'resume_id' => $this->resumeId,
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'binding_version' => $this->bindingVersion,
        ];
    }
}
