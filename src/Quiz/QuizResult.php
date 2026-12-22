<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

final readonly class QuizResult
{
    /**
     * @param  list<array{name: string, label: string, raw: float, max: float}>  $sections
     * @param  list<QuizQuestionResult>  $questions
     */
    public function __construct(
        public string $attemptId,
        public int $attemptNumber,
        public ?int $attemptsRemaining,
        public ?string $retryAvailableAt,
        public float $scoreRaw,
        public float $scoreMax,
        public float $scorePercent,
        public ?float $passMark,
        public ?bool $passed,
        public bool $revealed,
        public QuizResultView $view,
        public array $sections = [],
        public array $questions = [],
        public bool $showPoints = true,
    ) {}

    public function question(string $path): ?QuizQuestionResult
    {
        foreach ($this->questions as $question) {
            if ($question->question === $path) {
                return $question;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $questions = $this->view === QuizResultView::ScoreOnly
            ? []
            : array_map(
                fn (QuizQuestionResult $question): array => $question->toArray(
                    showPoints: $this->showPoints,
                    revealed: $this->revealed,
                ),
                $this->questions,
            );

        return [
            'attemptId' => $this->attemptId,
            'attemptNumber' => $this->attemptNumber,
            'attemptsRemaining' => $this->attemptsRemaining,
            'retryAvailableAt' => $this->retryAvailableAt,
            'scoreRaw' => $this->scoreRaw,
            'scoreMax' => $this->scoreMax,
            'scorePercent' => $this->scorePercent,
            'passMark' => $this->passMark,
            'passed' => $this->passed,
            'revealed' => $this->revealed,
            'view' => $this->view->value,
            'sections' => $this->sections,
            'questions' => $questions,
        ];
    }

    /**
     * Canonical `form_submissions.meta.quiz` payload.
     *
     * @return array{attempt_id: string, passed?: bool, score: float}
     */
    public function toSubmissionMeta(): array
    {
        $meta = [
            'attempt_id' => $this->attemptId,
            'score' => $this->scorePercent,
        ];

        if ($this->passed !== null) {
            $meta['passed'] = $this->passed;
        }

        return $meta;
    }
}
