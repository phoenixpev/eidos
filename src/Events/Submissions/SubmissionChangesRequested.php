<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SubmissionChangesRequested implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormSubmission $submission,
        public string $transition = 'request_changes',
        public ?string $fromStatus = 'in_review',
        public ?string $toStatus = 'changes_requested',
        public ?Authenticatable $actor = null,
        public ?string $comment = null,
        public int $fieldFlagCount = 0,
        public ?CarbonImmutable $editableUntil = null,
    ) {}

    /**
     * @return array<string, int|string|bool|null>
     */
    public function toArray(): array
    {
        return [
            ...SubmissionReviewStarted::summarize($this->submission, $this->transition, $this->fromStatus, $this->toStatus, $this->actor, $this->comment),
            'field_flag_count' => $this->fieldFlagCount,
            'editable_until' => $this->editableUntil?->toIso8601String(),
        ];
    }
}
