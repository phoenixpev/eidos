<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

use Eidos\Forms\Privacy\Retention\LegalHoldSubjectRef;

final readonly class PrivacyRecordRef
{
    /**
     * @param  'subject'|'mention'  $role
     * @param  list<string>  $matchedFieldPaths
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $resource,
        public string $recordId,
        public string $role = 'subject',
        public array $matchedFieldPaths = [],
        public ?string $tenantId = null,
        public ?string $formKey = null,
        public ?string $submissionId = null,
        public int $fileCount = 0,
        public int $fileBytes = 0,
        public string $matchedBy = 'index',
        public array $metadata = [],
    ) {}

    /**
     * @param  list<array{type: string, hash: string}>  $subjectHashes
     */
    public function toLegalHoldRef(array $subjectHashes = []): LegalHoldSubjectRef
    {
        return new LegalHoldSubjectRef(
            tenantId: $this->tenantId,
            formKey: $this->formKey,
            submissionId: $this->submissionId ?? ($this->resource === 'form_submissions' ? $this->recordId : null),
            subjectHashes: $subjectHashes,
            resource: $this->resource,
            recordId: $this->recordId,
        );
    }
}
