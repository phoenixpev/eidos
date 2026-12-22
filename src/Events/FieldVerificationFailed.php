<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class FieldVerificationFailed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public int|string|null $tenantId,
        public string $field,
        public string $channel,
        public string $verificationId,
        public int $attemptsRemaining,
    ) {}

    /**
     * Return a redacted event payload with zero raw emails, phones, OTPs, tokens, or IPs.
     *
     * @return array{
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     field: string,
     *     channel: string,
     *     verification_id: string,
     *     attempts_remaining: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'field' => $this->field,
            'channel' => $this->channel,
            'verification_id' => $this->verificationId,
            'attempts_remaining' => $this->attemptsRemaining,
        ];
    }
}
