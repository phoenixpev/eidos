<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

use Closure;
use Eidos\Forms\Contracts\QuestionGraderContract;

/**
 * Server-only question answer key.
 *
 * SECURITY: Intentionally does NOT implement JsonSerializable or expose toArray().
 */
final readonly class QuestionKey
{
    /**
     * @param  Closure|class-string<QuestionGraderContract>|QuestionGraderContract|null  $grader
     */
    public function __construct(
        public mixed $correct = null,
        public float $points = 1.0,
        public float $penalty = 0.0,
        public MultiChoiceScoring $multiChoiceScoring = MultiChoiceScoring::AllOrNothing,
        public ?AnswerMatch $match = null,
        public RankingScoring $rankingScoring = RankingScoring::ExactOrder,
        public ?string $feedbackCorrect = null,
        public ?string $feedbackIncorrect = null,
        public ?string $feedbackPartial = null,
        public ?string $explanation = null,
        public Closure|string|QuestionGraderContract|null $grader = null,
        public bool $ungraded = false,
    ) {}

    public function feedbackFor(QuizOutcome $outcome): ?string
    {
        return match ($outcome) {
            QuizOutcome::Correct => $this->feedbackCorrect,
            QuizOutcome::Incorrect, QuizOutcome::Unanswered => $this->feedbackIncorrect,
            QuizOutcome::Partial => $this->feedbackPartial ?? $this->feedbackIncorrect,
        };
    }
}
