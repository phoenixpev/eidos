<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

final readonly class QuizCheckResult
{
    /**
     * @param  list<string>|null  $correctAnswerLabels
     */
    public function __construct(
        public string $question,
        public QuizOutcome $outcome,
        public ?float $awarded = null,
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
            'outcome' => $this->outcome->value,
            'awarded' => $showPoints ? $this->awarded : null,
            'feedback' => $this->feedback,
            'explanation' => $revealed ? $this->explanation : null,
        ];

        if ($revealed && $this->hasCorrectAnswer) {
            $payload['correctAnswer'] = $this->correctAnswer;
            $payload['correctAnswerLabels'] = $this->correctAnswerLabels ?? [];
        }

        return $payload;
    }
}
