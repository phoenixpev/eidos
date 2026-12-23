<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Reminders;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DraftReminderSent implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $reminderId,
        public string $formKey,
        public string $draftId,
        public int $sequence,
        public string $sentAt,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array{
     *     reminder_id: string,
     *     form_key: string,
     *     draft_id: string,
     *     sequence: int,
     *     sent_at: string,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'reminder_id' => $this->reminderId,
            'form_key' => $this->formKey,
            'draft_id' => $this->draftId,
            'sequence' => $this->sequence,
            'sent_at' => $this->sentAt,
            'tenant_id' => $this->tenantId,
        ];
    }
}
