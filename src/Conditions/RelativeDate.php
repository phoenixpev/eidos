<?php

declare(strict_types=1);

namespace Eidos\Forms\Conditions;

use JsonSerializable;

/**
 * Serializable relative date operand for date comparison operators (E10 §2).
 */
final readonly class RelativeDate implements JsonSerializable
{
    private function __construct(
        public string $relative,
        public ?int $offsetDays = null,
        public ?int $offsetMinutes = null,
    ) {}

    public static function today(int $offsetDays = 0): self
    {
        return new self(relative: 'today', offsetDays: $offsetDays);
    }

    public static function now(int $offsetMinutes = 0): self
    {
        return new self(relative: 'now', offsetMinutes: $offsetMinutes);
    }

    /**
     * @return array{relative: string, offsetDays?: int, offsetMinutes?: int}
     */
    public function toArray(): array
    {
        if ($this->relative === 'today') {
            return [
                'relative' => 'today',
                'offsetDays' => $this->offsetDays ?? 0,
            ];
        }

        return [
            'relative' => 'now',
            'offsetMinutes' => $this->offsetMinutes ?? 0,
        ];
    }

    /**
     * @return array{relative: string, offsetDays?: int, offsetMinutes?: int}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
