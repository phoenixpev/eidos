<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class TimerResumed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $timerId,
        public string $formKey,
        public string $scope,
        public int $pausedSeconds,
        public ?string $deadlineAt = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'timer_id' => $this->timerId,
            'form_key' => $this->formKey,
            'scope' => $this->scope,
            'paused_seconds' => $this->pausedSeconds,
            'deadline_at' => $this->deadlineAt,
            'tenant_id' => $this->tenantId,
        ];
    }
}
