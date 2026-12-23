<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

final readonly class HistoricalSchemaMissing
{
    /**
     * @param  'missing_archive'|'unsupported_format'  $reason
     */
    public function __construct(
        public string $submissionId,
        public string $formKey,
        public string $schemaHash,
        public string $reason = 'missing_archive',
    ) {}

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'submission_id' => $this->submissionId,
            'form_key' => $this->formKey,
            'schema_hash' => $this->schemaHash,
            'reason' => $this->reason,
        ];
    }
}
