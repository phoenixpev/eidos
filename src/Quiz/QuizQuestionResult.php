<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

final readonly class QuizQuestionResult
{
    /**
     * @param  list<string>  $yourAnswerLabels
     * @param  list<string>|null  $correctAnswerLabels
     */
    public function __construct(
        public string $question,
        public string $label,
        public QuizOutcome $outcome,
        public ?float $awarded,
        public ?float $max,
        public array $yourAnswerLabels = [],
        public ?string $feedback = null,
        public ?string $explanation = null,
        public bool $hasCorrectAnswer = false,
        public mixed $correctAnswer = null,
        public ?array $correctAnswerLabels = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $showPoints = true, bool $revealed = false): array
    {
        $payload = [
            'question' => $this->question,
            'label' => $this->label,
            'outcome' => $this->outcome->value,
            'awarded' => $showPoints ? $this->awarded : null,
            'max' => $showPoints ? $this->max : null,
            'yourAnswerLabels' => $this->yourAnswerLabels,
            'feedback' => $this->feedback,
            'explanation' => $revealed ? $this->explanation : null,
        ];

        if ($revealed && $this->hasCorrectAnswer) {
            $payload['correctAnswer'] = $this->correctAnswer;
            $payload['correctAnswerLabels'] = $this->correctAnswerLabels ?? [];
        }

        return $payload;
    }

    /**
     * Persisted summary stored in `form_quiz_attempts.question_results` (no raw answers).
     *
     * @return array{awarded: float, max: float, outcome: string}
     */
    public function toStorageSummary(): array
    {
        return [
            'awarded' => $this->awarded ?? 0.0,
            'max' => $this->max ?? 0.0,
            'outcome' => $this->outcome->value,
        ];
    }
}
