<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SubmissionSendCancelled implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormSubmission $submission,
        public string $reason = 'undo',
    ) {}

    /**
     * @return array<string, int|string|bool|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->submission->id,
            'reference' => $this->submission->reference,
            'form_key' => $this->submission->form_key,
            'tenant_id' => $this->submission->tenant_id,
            'processing_status' => $this->submission->processing_status,
            'reason' => $this->reason,
        ];
    }
}
