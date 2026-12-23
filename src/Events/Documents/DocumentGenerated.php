<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Documents;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DocumentGenerated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $documentId,
        public ?string $submissionId,
        public string $templateKey,
        public string $kind,
        public int $revision,
        public string $format,
        public int $sizeBytes,
        public string $sha256,
        public string $generatedAt,
        public ?string $envelopeId = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     document_id: string,
     *     submission_id: string|null,
     *     envelope_id: string|null,
     *     template_key: string,
     *     kind: string,
     *     revision: int,
     *     format: string,
     *     size_bytes: int,
     *     sha256: string,
     *     generated_at: string,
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
            'kind' => $this->kind,
            'revision' => $this->revision,
            'format' => $this->format,
            'size_bytes' => $this->sizeBytes,
            'sha256' => $this->sha256,
            'generated_at' => $this->generatedAt,
            'tenant_id' => $this->tenantId,
        ];
    }
}
