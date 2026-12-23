<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Signing;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class EnvelopeExpired implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $envelopeId,
        public string $submissionId,
        public string $envelopeKey,
        public string $expiredAt,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     envelope_id: string,
     *     submission_id: string,
     *     envelope_key: string,
     *     expired_at: string,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'envelope_id' => $this->envelopeId,
            'submission_id' => $this->submissionId,
            'envelope_key' => $this->envelopeKey,
            'expired_at' => $this->expiredAt,
            'tenant_id' => $this->tenantId,
        ];
    }
}
