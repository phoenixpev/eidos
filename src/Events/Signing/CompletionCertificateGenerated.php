<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Signing;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class CompletionCertificateGenerated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $envelopeId,
        public string $documentId,
        public string $sha256,
        public int $sizeBytes,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     envelope_id: string,
     *     document_id: string,
     *     sha256: string,
     *     size_bytes: int,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'envelope_id' => $this->envelopeId,
            'document_id' => $this->documentId,
            'sha256' => $this->sha256,
            'size_bytes' => $this->sizeBytes,
            'tenant_id' => $this->tenantId,
        ];
    }
}
