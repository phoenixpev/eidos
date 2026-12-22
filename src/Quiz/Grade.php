<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

final readonly class Grade
{
    public function __construct(
        public float $awarded,
        public float $max,
        public QuizOutcome $outcome,
    ) {}

    public static function of(float $awarded, float $max, QuizOutcome $outcome): self
    {
        return new self($awarded, $max, $outcome);
    }
}
