<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

final readonly class SubmissionDecryptionFailed
{
    public function __construct(
        public string $submissionId,
        public string $formKey,
        public ?string $tenantId = null,
        public ?string $exceptionClass = null,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->submissionId,
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'exception_class' => $this->exceptionClass,
        ];
    }
}
