<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Signing;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class EnvelopeStarted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $envelopeId,
        public string $submissionId,
        public string $envelopeKey,
        public int $currentOrder,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     envelope_id: string,
     *     submission_id: string,
     *     envelope_key: string,
     *     current_order: int,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'envelope_id' => $this->envelopeId,
            'submission_id' => $this->submissionId,
            'envelope_key' => $this->envelopeKey,
            'current_order' => $this->currentOrder,
            'tenant_id' => $this->tenantId,
        ];
    }
}
