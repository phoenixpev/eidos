<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

final readonly class LegalHoldSubjectRef
{
    /**
     * @param  list<array{type: string, hash: string}>  $subjectHashes
     */
    public function __construct(
        public ?string $tenantId = null,
        public ?string $formKey = null,
        public ?string $submissionId = null,
        public array $subjectHashes = [],
        public ?string $resource = null,
        public ?string $recordId = null,
    ) {}
}
