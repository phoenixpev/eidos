<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

use Eidos\Forms\Models\FormSubmissionExport;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SubmissionExportFailed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormSubmissionExport $export,
        public string $reason = 'export_failed',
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
            'reason' => $this->reason,
        ];
    }
}
