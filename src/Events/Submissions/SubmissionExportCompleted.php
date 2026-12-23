<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

use Eidos\Forms\Models\FormSubmissionExport;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SubmissionExportCompleted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormSubmissionExport $export,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->export->id,
            'form_key' => $this->export->form_key,
            'tenant_id' => $this->export->tenant_id,
            'format' => $this->export->format,
            'status' => $this->export->status,
            'row_count' => $this->export->row_count,
            'byte_size' => $this->export->byte_size,
        ];
    }
}
