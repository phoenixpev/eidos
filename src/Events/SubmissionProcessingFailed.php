<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Models\FormSubmission;

final readonly class SubmissionProcessingFailed
{
    public function __construct(
        public FormSubmission $submission,
        public ?string $errorClass = null,
        public ?string $errorCode = null,
    ) {}

    /**
     * Return a redacted, zero-PII representation safe for logs and alerting.
     *
     * @return array<string, int|string|bool|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->submission->id,
            'reference' => $this->submission->reference,
            'form_key' => $this->submission->form_key,
            'form_version' => $this->submission->form_version,
            'schema_hash' => $this->submission->schema_hash,
            'status' => $this->submission->status,
            'processing_status' => $this->submission->processing_status,
            'tenant_id' => $this->submission->tenant_id,
            'transient' => $this->submission->transient,
            'error_class' => $this->errorClass,
            'error_code' => $this->errorCode,
        ];
    }
}
