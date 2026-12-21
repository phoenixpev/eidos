<?php

declare(strict_types=1);

namespace Eidos\Forms\Availability;

use InvalidArgumentException;

final readonly class AvailabilityState
{
    public const STATUS_OPEN = 'open';

    public const STATUS_NOT_YET_OPEN = 'not_yet_open';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_QUOTA_REACHED = 'quota_reached';

    /** @var list<string> */
    private const ALLOWED_STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_NOT_YET_OPEN,
        self::STATUS_CLOSED,
        self::STATUS_QUOTA_REACHED,
    ];

    /**
     * @param  array{title: string, message: string}|null  $closedView
     */
    public function __construct(
        public bool $open,
        public string $status,
        public ?string $opensAt = null,
        public ?string $closesAt = null,
        public ?int $remaining = null,
        public ?array $closedView = null,
    ) {
        if (! in_array($this->status, self::ALLOWED_STATUSES, true)) {
            throw new InvalidArgumentException(
                "Invalid availability status [{$this->status}]. Expected one of: ".implode(', ', self::ALLOWED_STATUSES).'.',
            );
        }

        if ($this->remaining !== null && $this->remaining < 0) {
            throw new InvalidArgumentException(
                "Invalid remaining quota [{$this->remaining}]. Expected null or a non-negative integer.",
            );
        }
    }

    /**
     * Serialize to the Spec §3.6 FormAvailabilityState payload shape.
     *
     * @return array{
     *     open: bool,
     *     status: string,
     *     opensAt: string|null,
     *     closesAt: string|null,
     *     remaining: int|null,
     *     closedView: array{title: string, message: string}|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'open' => $this->open,
            'status' => $this->status,
            'opensAt' => $this->opensAt,
            'closesAt' => $this->closesAt,
            'remaining' => $this->remaining,
            'closedView' => $this->closedView,
        ];
    }
}
