<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class ReceiptPdfGenerated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $submissionId,
        public string $reference,
        public string $formKey,
        public int $bytesLength,
        public ?string $tenantId = null,
    ) {}

    /**
     * Return a redacted, zero-PII/zero-bytes payload safe for logs and archival hooks.
     *
     * @return array{
     *     submission_id: string,
     *     reference: string,
     *     form_key: string,
     *     bytes_length: int,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'submission_id' => $this->submissionId,
            'reference' => $this->reference,
            'form_key' => $this->formKey,
            'bytes_length' => $this->bytesLength,
            'tenant_id' => $this->tenantId,
        ];
    }
}
