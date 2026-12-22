<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

use Carbon\CarbonInterval;
use Eidos\Forms\Contracts\QuizAnswerKeyProviderContract;

final readonly class QuizConfig
{
    /**
     * @param  class-string<QuizAnswerKeyProviderContract>|QuizAnswerKeyProviderContract|null  $answerKey
     */
    public function __construct(
        public ?float $passMark = null,
        public QuizFeedback $feedback = QuizFeedback::AfterSubmit,
        public AnswerReveal $reveal = AnswerReveal::Never,
        public ?int $attempts = null,
        public AttemptScope $attemptScope = AttemptScope::Session,
        public ?CarbonInterval $retryAfter = null,
        public ?string $scoreFormula = null,
        public QuizResultView $resultView = QuizResultView::Detailed,
        public bool $showPoints = true,
        public bool $allowNegative = false,
        public string|QuizAnswerKeyProviderContract|null $answerKey = null,
        public bool $formClosed = false,
    ) {
        if ($this->passMark !== null && ! is_finite($this->passMark)) {
            throw new \InvalidArgumentException('Quiz passMark must be a finite number or null.');
        }

        if ($this->attempts !== null && $this->attempts < 1) {
            throw new \InvalidArgumentException('Quiz attempts limit must be at least 1 or null.');
        }

        if (is_string($this->answerKey) && (! class_exists($this->answerKey) || ! is_a($this->answerKey, QuizAnswerKeyProviderContract::class, true))) {
            throw new \InvalidArgumentException("Quiz answer key provider [{$this->answerKey}] must implement QuizAnswerKeyProviderContract.");
        }
    }

    /**
     * Public subset safe for client serialization (never includes answer keys or scoreFormula).
     *
     * @param  array<string, array<string, mixed>>  $locked
     * @return array{
     *     attemptId: string,
     *     attemptNumber: int,
     *     attemptsAllowed: int|null,
     *     feedback: string,
     *     passMark: float|null,
     *     showPoints: bool,
     *     locked: array<string, array<string, mixed>>,
     * }
     */
    public function toPublicArray(string $attemptId, int $attemptNumber, array $locked = []): array
    {
        return [
            'attemptId' => $attemptId,
            'attemptNumber' => $attemptNumber,
            'attemptsAllowed' => $this->attempts,
            'feedback' => $this->feedback->value,
            'passMark' => $this->passMark,
            'showPoints' => $this->showPoints,
            'locked' => $locked,
        ];
    }
}
