<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SubmissionResubmitted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormSubmission $submission,
        public string $transition = 'resubmit',
        public ?string $fromStatus = 'changes_requested',
        public ?string $toStatus = 'resubmitted',
        public ?Authenticatable $actor = null,
        public ?string $comment = null,
    ) {}

    /**
     * @return array<string, int|string|bool|null>
     */
    public function toArray(): array
    {
        return SubmissionReviewStarted::summarize($this->submission, $this->transition, $this->fromStatus, $this->toStatus, $this->actor, $this->comment);
    }
}
