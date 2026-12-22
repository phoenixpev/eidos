<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class FormInvitationRedeemed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $invitationId,
        public string $formKey,
        public int|string|null $tenantId,
        public ?string $submissionId = null,
        public int $submissionsCount = 1,
    ) {}

    /**
     * Return a redacted event payload with zero raw emails or invitation tokens.
     *
     * @return array{
     *     invitation_id: string,
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     submission_id: ?string,
     *     submissions_count: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'invitation_id' => $this->invitationId,
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'submission_id' => $this->submissionId,
            'submissions_count' => $this->submissionsCount,
        ];
    }
}
