<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SubmissionSlaBreached implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormSubmission $submission,
        public string $stage,
        public int $round,
        public CarbonImmutable $dueAt,
        public CarbonImmutable $breachedAt,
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
            'due_at' => $this->dueAt->toIso8601String(),
            'breached_at' => $this->breachedAt->toIso8601String(),
        ];
    }
}
