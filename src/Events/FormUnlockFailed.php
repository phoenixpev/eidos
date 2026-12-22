<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class FormUnlockFailed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public int|string|null $tenantId,
        public int $attemptsRemaining,
        public ?string $ipHash = null,
    ) {}

    /**
     * Return a redacted event payload with zero raw passwords, tokens, or IP addresses.
     *
     * @return array{
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     attempts_remaining: int,
     *     ip_hash: ?string,
     * }
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'attempts_remaining' => $this->attemptsRemaining,
            'ip_hash' => $this->ipHash,
        ];
    }
}
