<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class ModerationProviderFailed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public string $moderator,
        public string $reason,
        public int|string|null $tenantId = null,
    ) {}

    /**
     * Return a redacted payload containing zero raw content, API credentials, or PII.
     *
     * @return array{
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     moderator: string,
     *     reason: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'moderator' => $this->moderator,
            'reason' => $this->reason,
        ];
    }
}
