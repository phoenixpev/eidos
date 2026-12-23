<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SubmissionStageEntered implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<array{type: string, id: string, label: string}>  $candidates
     */
    public function __construct(
        public FormSubmission $submission,
        public string $stage,
        public int $round,
        public array $candidates = [],
        public int $required = 1,
        public ?CarbonImmutable $dueAt = null,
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
            'stage' => $this->stage,
            'round' => $this->round,
            'candidate_count' => count($this->candidates),
            'required' => $this->required,
            'due_at' => $this->dueAt?->toIso8601String(),
        ];
    }
}
