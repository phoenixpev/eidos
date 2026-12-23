<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Model;

final readonly class SubmissionTransitioned implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormSubmission $submission,
        public string $transition,
        public ?string $fromStatus = null,
        public ?string $toStatus = null,
        public ?Authenticatable $actor = null,
        public ?string $comment = null,
    ) {}

    /**
     * @return array<string, int|string|bool|null>
     */
    public function toArray(): array
    {
        $actorType = $this->actor instanceof Model
            ? $this->actor->getMorphClass()
            : ($this->actor !== null ? $this->actor::class : null);
        $rawActorId = $this->actor instanceof Model
            ? $this->actor->getKey()
            : $this->actor?->getAuthIdentifier();
        $actorId = is_int($rawActorId) || is_string($rawActorId) ? (string) $rawActorId : null;

        return [
            'id' => $this->submission->id,
            'reference' => $this->submission->reference,
            'form_key' => $this->submission->form_key,
            'tenant_id' => $this->submission->tenant_id,
            'transition' => $this->transition,
            'from_status' => $this->fromStatus,
            'to_status' => $this->toStatus,
            'stage' => $this->submission->workflow_stage,
            'round' => $this->submission->workflow_round,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'has_comment' => $this->comment !== null && trim($this->comment) !== '',
        ];
    }
}
