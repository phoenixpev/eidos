<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

final readonly class TimerState
{
    /**
     * @param  list<int>  $warnAt
     * @param  array{seconds: int, remaining: int, promptSeconds: int}|null  $extension
     * @param  array{remainingPauses: int, remainingSeconds: int}|null  $pause
     */
    public function __construct(
        public string $id,
        public string $scope,
        public TimerStatus $status,
        public ?string $startedAt,
        public ?string $deadlineAt,
        public int $durationSeconds,
        public float $multiplier,
        public TimerExpiry $onExpire,
        public array $warnAt,
        public int $graceSeconds,
        public ?array $extension = null,
        public ?array $pause = null,
        public bool $essential = false,
    ) {}

    /**
     * @return array{
     *     id: string,
     *     scope: string,
     *     status: string,
     *     startedAt: string|null,
     *     deadlineAt: string|null,
     *     durationSeconds: int,
     *     multiplier: float,
     *     onExpire: string,
     *     warnAt: list<int>,
     *     graceSeconds: int,
     *     extension: array{seconds: int, remaining: int, promptSeconds: int}|null,
     *     pause: array{remainingPauses: int, remainingSeconds: int}|null,
     *     essential: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'scope' => $this->scope,
            'status' => $this->status->value,
            'startedAt' => $this->startedAt,
            'deadlineAt' => $this->deadlineAt,
            'durationSeconds' => $this->durationSeconds,
            'multiplier' => $this->multiplier,
            'onExpire' => $this->onExpire->value,
            'warnAt' => $this->warnAt,
            'graceSeconds' => $this->graceSeconds,
            'extension' => $this->extension,
            'pause' => $this->pause,
            'essential' => $this->essential,
        ];
    }
}
