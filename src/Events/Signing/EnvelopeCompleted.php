<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Signing;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class EnvelopeCompleted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $envelopeId,
        public string $submissionId,
        public string $envelopeKey,
        public string $completedAt,
        public ?string $finalDocumentId = null,
        public ?string $certificateDocumentId = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     envelope_id: string,
     *     submission_id: string,
     *     envelope_key: string,
     *     completed_at: string,
     *     final_document_id: string|null,
     *     certificate_document_id: string|null,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'envelope_id' => $this->envelopeId,
            'submission_id' => $this->submissionId,
            'envelope_key' => $this->envelopeKey,
            'completed_at' => $this->completedAt,
            'final_document_id' => $this->finalDocumentId,
            'certificate_document_id' => $this->certificateDocumentId,
            'tenant_id' => $this->tenantId,
        ];
    }
}
