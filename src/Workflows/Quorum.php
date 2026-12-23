<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows;

use InvalidArgumentException;

final readonly class Quorum
{
    public const MODE_ANY = 'any';

    public const MODE_ALL = 'all';

    public const MODE_AT_LEAST = 'at_least';

    /**
     * @param  self::MODE_*  $mode
     */
    private function __construct(
        public string $mode,
        public int $count,
    ) {}

    public static function any(): self
    {
        return new self(self::MODE_ANY, 1);
    }

    public static function all(): self
    {
        return new self(self::MODE_ALL, 0);
    }

    public static function atLeast(int $count): self
    {
        if ($count < 1) {
            throw new InvalidArgumentException('Quorum::atLeast() requires a count of at least 1.');
        }

        return new self(self::MODE_AT_LEAST, $count);
    }

    public function requiresEnumerable(): bool
    {
        return $this->mode === self::MODE_ALL || $this->mode === self::MODE_AT_LEAST;
    }

    public function requiredFor(int $candidateCount): int
    {
        return match ($this->mode) {
            self::MODE_ALL => max(1, $candidateCount),
            self::MODE_AT_LEAST => $this->count,
            default => 1,
        };
    }
}
