<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

final readonly class ErasureOutcome
{
    /**
     * @param  'deleted'|'anonymised'|'fields_purged'|'withheld'|'failed'  $status
     * @param  list<string>  $erasedSubmissionIds
     */
    public function __construct(
        public string $resource,
        public string $recordId,
        public string $status,
        public int $filesDeleted = 0,
        public int $fileErrors = 0,
        public array $erasedSubmissionIds = [],
        public ?string $error = null,
    ) {}
}
