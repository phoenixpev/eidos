<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class VerificationSendThrottled implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public int|string|null $tenantId,
        public string $scope,
        public ?string $field = null,
        public ?string $channel = null,
    ) {}

    /**
     * Return a redacted event payload with zero raw emails, phones, OTPs, tokens, or IPs.
     *
     * @return array{
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     scope: string,
     *     field: ?string,
     *     channel: ?string,
     * }
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'scope' => $this->scope,
            'field' => $this->field,
            'channel' => $this->channel,
        ];
    }
}
