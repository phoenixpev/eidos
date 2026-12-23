<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SubmissionApprovalRecorded implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormSubmission $submission,
        public string $approvalId,
        public string $stage,
        public int $round,
        public string $decision,
        public string $approverType,
        public string $approverId,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->submission->id,
            'reference' => $this->submission->reference,
            'form_key' => $this->submission->form_key,
            'tenant_id' => $this->submission->tenant_id,
            'approval_id' => $this->approvalId,
            'stage' => $this->stage,
            'round' => $this->round,
            'decision' => $this->decision,
            'approver_type' => $this->approverType,
            'approver_id' => $this->approverId,
        ];
    }
}
