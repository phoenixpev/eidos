<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

final readonly class CapacitySnapshot
{
    public function __construct(
        public ?int $capacity,
        public int $confirmed,
        public int $held,
        public int $waitlisted,
        public ?int $remaining,
        public CapacityState $state,
    ) {}

    public static function fromCounts(
        ?int $capacity,
        int $confirmed,
        int $held,
        int $waitlisted,
        int $lowThreshold = 5,
        bool $waitlistEnabled = false,
        ?int $maxWaitlist = null,
    ): self {
        if ($capacity === null) {
            return new self(
                capacity: null,
                confirmed: $confirmed,
                held: $held,
                waitlisted: $waitlisted,
                remaining: null,
                state: CapacityState::Available,
            );
        }

        $remaining = max(0, $capacity - ($confirmed + $held));

        if ($remaining === 0) {
            $waitlistOpen = $waitlistEnabled && ($maxWaitlist === null || $waitlisted < $maxWaitlist);
            $state = $waitlistOpen ? CapacityState::Waitlist : CapacityState::Full;
        } elseif ($remaining <= $lowThreshold) {
            $state = CapacityState::Low;
        } else {
            $state = CapacityState::Available;
        }

        return new self(
            capacity: $capacity,
            confirmed: $confirmed,
            held: $held,
            waitlisted: $waitlisted,
            remaining: $remaining,
            state: $state,
        );
    }

    /**
     * Public representation omitting claimant counts beyond remaining visibility threshold.
     *
     * @return array{state: string, remaining: int|null}
     */
    public function toPublicArray(?int $showRemainingBelow = null): array
    {
        $visibleRemaining = $this->remaining;
        if ($visibleRemaining !== null && $showRemainingBelow !== null && $visibleRemaining > $showRemainingBelow) {
            $visibleRemaining = null;
        }

        return [
            'state' => $this->state->value,
            'remaining' => $visibleRemaining,
        ];
    }
}
