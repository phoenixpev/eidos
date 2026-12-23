<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

enum Sensitivity: string
{
    case Standard = 'standard';
    case Sensitive = 'sensitive';
    case Special = 'special';

    public function rank(): int
    {
        return match ($this) {
            self::Standard => 1,
            self::Sensitive => 2,
            self::Special => 3,
        };
    }

    public function isAtLeast(self $other): bool
    {
        return $this->rank() >= $other->rank();
    }

    public static function highest(self ...$sensitivities): ?self
    {
        $max = null;

        foreach ($sensitivities as $sensitivity) {
            if ($max === null || $sensitivity->rank() > $max->rank()) {
                $max = $sensitivity;
            }
        }

        return $max;
    }
}
