<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Model;

final readonly class SubmissionReviewStarted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormSubmission $submission,
        public string $transition = 'start_review',
        public ?string $fromStatus = null,
        public ?string $toStatus = 'in_review',
        public ?Authenticatable $actor = null,
        public ?string $comment = null,
    ) {}

    /**
     * @return array<string, int|string|bool|null>
     */
    public function toArray(): array
    {
        return self::summarize($this->submission, $this->transition, $this->fromStatus, $this->toStatus, $this->actor, $this->comment);
    }

    /**
     * @return array<string, int|string|bool|null>
     */
    public static function summarize(
        FormSubmission $submission,
        string $transition,
        ?string $fromStatus,
        ?string $toStatus,
        ?Authenticatable $actor,
        ?string $comment,
    ): array {
        $actorType = $actor instanceof Model
            ? $actor->getMorphClass()
            : ($actor !== null ? $actor::class : null);
        $rawActorId = $actor instanceof Model
            ? $actor->getKey()
            : $actor?->getAuthIdentifier();
        $actorId = is_int($rawActorId) || is_string($rawActorId) ? (string) $rawActorId : null;

        return [
            'id' => $submission->id,
            'reference' => $submission->reference,
            'form_key' => $submission->form_key,
            'tenant_id' => $submission->tenant_id,
            'transition' => $transition,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'stage' => $submission->workflow_stage,
            'round' => $submission->workflow_round,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'has_comment' => $comment !== null && trim($comment) !== '',
        ];
    }
}
