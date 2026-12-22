<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class TimerStarted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $timerId,
        public string $formKey,
        public string $scope,
        public int $durationSeconds,
        public float $multiplier,
        public ?string $deadlineAt = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, int|float|string|null>
     */
    public function toArray(): array
    {
        return [
            'timer_id' => $this->timerId,
            'form_key' => $this->formKey,
            'scope' => $this->scope,
            'duration_seconds' => $this->durationSeconds,
            'multiplier' => $this->multiplier,
            'deadline_at' => $this->deadlineAt,
            'tenant_id' => $this->tenantId,
        ];
    }
}
