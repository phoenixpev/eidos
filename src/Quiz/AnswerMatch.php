<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

use Eidos\Forms\Engine\PortableRegex;

final readonly class AnswerMatch
{
    private function __construct(
        public string $mode,
        public ?string $pattern = null,
        public string $flags = '',
        public float $tolerance = 0.0,
    ) {}

    public static function exact(): self
    {
        return new self('exact');
    }

    public static function caseInsensitive(): self
    {
        return new self('case_insensitive');
    }

    public static function regex(string $pattern, string $flags = ''): self
    {
        PortableRegex::compile($pattern, flags: $flags);

        return new self('regex', pattern: $pattern, flags: $flags);
    }

    public static function numeric(float $tolerance = 0.0): self
    {
        if (! is_finite($tolerance) || $tolerance < 0.0) {
            throw new \InvalidArgumentException('Numeric match tolerance must be a finite non-negative number.');
        }

        return new self('numeric', tolerance: $tolerance);
    }
}
