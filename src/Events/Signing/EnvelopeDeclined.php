<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Signing;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class EnvelopeDeclined implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $envelopeId,
        public string $submissionId,
        public string $envelopeKey,
        public string $declinedAt,
        public string $policy,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     envelope_id: string,
     *     submission_id: string,
     *     envelope_key: string,
     *     declined_at: string,
     *     policy: string,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'envelope_id' => $this->envelopeId,
            'submission_id' => $this->submissionId,
            'envelope_key' => $this->envelopeKey,
            'declined_at' => $this->declinedAt,
            'policy' => $this->policy,
            'tenant_id' => $this->tenantId,
        ];
    }
}
