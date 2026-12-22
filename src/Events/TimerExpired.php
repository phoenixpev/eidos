<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class TimerExpired implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $timerId,
        public string $formKey,
        public string $scope,
        public ?string $expiredAt = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'timer_id' => $this->timerId,
            'form_key' => $this->formKey,
            'scope' => $this->scope,
            'expired_at' => $this->expiredAt,
            'tenant_id' => $this->tenantId,
        ];
    }
}
