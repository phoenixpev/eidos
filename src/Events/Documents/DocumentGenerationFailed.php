<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Documents;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DocumentGenerationFailed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $documentId,
        public ?string $submissionId,
        public string $templateKey,
        public int $revision,
        public string $format,
        public int $attempts,
        public string $errorCode,
        public ?string $envelopeId = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     document_id: string,
     *     submission_id: string|null,
     *     envelope_id: string|null,
     *     template_key: string,
     *     revision: int,
     *     format: string,
     *     attempts: int,
     *     error_code: string,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'document_id' => $this->documentId,
            'submission_id' => $this->submissionId,
            'envelope_id' => $this->envelopeId,
            'template_key' => $this->templateKey,
            'revision' => $this->revision,
            'format' => $this->format,
            'attempts' => $this->attempts,
            'error_code' => $this->errorCode,
            'tenant_id' => $this->tenantId,
        ];
    }
}
