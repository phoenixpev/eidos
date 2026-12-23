<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Submissions;

use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Model;

final readonly class SubmissionEdited implements ShouldDispatchAfterCommit
{
    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    public function __construct(
        public FormSubmission $submission,
        public array $changes = [],
        public ?Authenticatable $actor = null,
    ) {}

    /**
     * Return a redacted representation exposing only changed field paths, never field values.
     *
     * @return array<string, int|string|list<string>|null>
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
            'form_version' => $this->submission->form_version,
            'tenant_id' => $this->submission->tenant_id,
            'edit_count' => $this->submission->edit_count,
            'changed_fields' => array_keys($this->changes),
            'actor_type' => $actorType,
            'actor_id' => $actorId,
        ];
    }
}
