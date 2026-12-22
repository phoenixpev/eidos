<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class FormInvitationSent implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $invitationId,
        public string $formKey,
        public int|string|null $tenantId,
        public int $sendCount = 1,
    ) {}

    /**
     * Return a redacted event payload with zero raw emails or invitation tokens.
     *
     * @return array{
     *     invitation_id: string,
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     send_count: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'invitation_id' => $this->invitationId,
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'send_count' => $this->sendCount,
        ];
    }
}
