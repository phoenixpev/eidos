<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Closure;
use Eidos\Forms\Contracts\QuestionGraderContract;
use Eidos\Forms\Quiz\AnswerMatch;
use Eidos\Forms\Quiz\MultiChoiceScoring;
use Eidos\Forms\Quiz\QuestionKey;
use Eidos\Forms\Quiz\RankingScoring;

/**
 * Server-only quiz scoring metadata for question fields.
 *
 * SECURITY: None of correctAnswer, penalty, feedback, explanation, or grader
 * may ever be emitted in toArray() or any client-visible schema payload.
 */
trait HasQuizScoring
{
    protected mixed $correctAnswer = null;

    protected bool $hasCorrectAnswer = false;

    protected float $quizPoints = 1.0;

    protected float $quizPenalty = 0.0;

    protected MultiChoiceScoring $multiChoiceScoring = MultiChoiceScoring::AllOrNothing;

    protected ?AnswerMatch $answerMatch = null;

    protected RankingScoring $rankingScoring = RankingScoring::ExactOrder;

    protected ?string $quizFeedbackCorrect = null;

    protected ?string $quizFeedbackIncorrect = null;

    protected ?string $quizFeedbackPartial = null;

    protected ?string $quizExplanation = null;

    /** @var Closure|class-string<QuestionGraderContract>|QuestionGraderContract|null */
    protected Closure|string|QuestionGraderContract|null $questionGrader = null;

    protected bool $quizUngraded = false;

    /** @var list<string> */
    protected array $quizTags = [];

    public function correct(mixed $answer): static
    {
        $this->correctAnswer = $answer;
        $this->hasCorrectAnswer = true;

        return $this;
    }

    public function points(float $points = 1.0): static
    {
        if (! is_finite($points) || $points < 0.0) {
            throw new \InvalidArgumentException('Quiz question points must be a finite non-negative number.');
        }

        $this->quizPoints = $points;

        return $this;
    }

    public function penalty(float $points): static
    {
        if (! is_finite($points) || $points < 0.0) {
            throw new \InvalidArgumentException('Quiz question penalty must be a finite non-negative number.');
        }

        $this->quizPenalty = $points;

        return $this;
    }

    public function scoring(MultiChoiceScoring|string $scoring): static
    {
        $this->multiChoiceScoring = is_string($scoring)
            ? MultiChoiceScoring::from($scoring)
            : $scoring;

        return $this;
    }

    public function matching(AnswerMatch $match): static
    {
        $this->answerMatch = $match;

        return $this;
    }

    public function rankingScoring(RankingScoring|string $scoring): static
    {
        $this->rankingScoring = is_string($scoring)
            ? RankingScoring::from($scoring)
            : $scoring;

        return $this;
    }

    public function feedback(
        ?string $correct = null,
        ?string $incorrect = null,
        ?string $partial = null,
    ): static {
        $this->quizFeedbackCorrect = $correct;
        $this->quizFeedbackIncorrect = $incorrect;
        $this->quizFeedbackPartial = $partial;

        return $this;
    }

    public function explanation(string $explanation): static
    {
        $this->quizExplanation = $explanation;

        return $this;
    }

    /**
     * @param  Closure|class-string<QuestionGraderContract>|QuestionGraderContract  $grader
     */
    public function gradeUsing(Closure|string|QuestionGraderContract $grader): static
    {
        if (is_string($grader) && (! class_exists($grader) || ! (new \ReflectionClass($grader))->implementsInterface(QuestionGraderContract::class))) {
            throw new \InvalidArgumentException("Question grader [{$grader}] must implement QuestionGraderContract.");
        }

        $this->questionGrader = $grader;

        return $this;
    }

    public function ungraded(bool $ungraded = true): static
    {
        $this->quizUngraded = $ungraded;

        return $this;
    }

    public function tag(string ...$tags): static
    {
        foreach ($tags as $tag) {
            $trimmed = trim($tag);
            if ($trimmed !== '' && ! in_array($trimmed, $this->quizTags, true)) {
                $this->quizTags[] = $trimmed;
            }
        }

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getQuizTags(): array
    {
        return $this->quizTags;
    }

    public function hasCorrectAnswer(): bool
    {
        return $this->hasCorrectAnswer;
    }

    public function getCorrectAnswer(): mixed
    {
        return $this->correctAnswer;
    }

    public function getQuizPoints(): float
    {
        return $this->quizPoints;
    }

    public function getQuizPenalty(): float
    {
        return $this->quizPenalty;
    }

    public function getMultiChoiceScoring(): MultiChoiceScoring
    {
        return $this->multiChoiceScoring;
    }

    public function getAnswerMatch(): ?AnswerMatch
    {
        return $this->answerMatch;
    }

    public function getRankingScoring(): RankingScoring
    {
        return $this->rankingScoring;
    }

    /**
     * @return array{correct: ?string, incorrect: ?string, partial: ?string}
     */
    public function getQuizFeedback(): array
    {
        return [
            'correct' => $this->quizFeedbackCorrect,
            'incorrect' => $this->quizFeedbackIncorrect,
            'partial' => $this->quizFeedbackPartial,
        ];
    }

    public function getQuizExplanation(): ?string
    {
        return $this->quizExplanation;
    }

    /**
     * @return Closure|class-string<QuestionGraderContract>|QuestionGraderContract|null
     */
    public function getQuestionGrader(): Closure|string|QuestionGraderContract|null
    {
        return $this->questionGrader;
    }

    public function isUngraded(): bool
    {
        return $this->quizUngraded;
    }

    public function isQuizGraded(): bool
    {
        if ($this->quizUngraded) {
            return false;
        }

        return $this->hasCorrectAnswer || $this->questionGrader !== null;
    }

    /**
     * Build the server-only QuestionKey for this field. Never serialize the return value to the client.
     */
    public function toQuestionKey(mixed $resolvedCorrectOverride = null, bool $useOverride = false): ?QuestionKey
    {
        $hasKey = $useOverride || $this->hasCorrectAnswer || $this->questionGrader !== null;
        if ($this->quizUngraded || ! $hasKey) {
            return null;
        }

        return new QuestionKey(
            correct: $useOverride ? $resolvedCorrectOverride : $this->correctAnswer,
            points: $this->quizPoints,
            penalty: $this->quizPenalty,
            multiChoiceScoring: $this->multiChoiceScoring,
            match: $this->answerMatch ?? AnswerMatch::exact(),
            rankingScoring: $this->rankingScoring,
            feedbackCorrect: $this->quizFeedbackCorrect,
            feedbackIncorrect: $this->quizFeedbackIncorrect,
            feedbackPartial: $this->quizFeedbackPartial,
            explanation: $this->quizExplanation,
            grader: $this->questionGrader,
            ungraded: $this->quizUngraded,
        );
    }

    /**
     * Public non-sensitive quiz descriptor safe for client serialization.
     *
     * @return array{points: float|null, graded: bool}
     */
    public function getPublicQuizSpec(bool $showPoints = true): array
    {
        $graded = $this->isQuizGraded();

        return [
            'points' => $graded && $showPoints ? $this->quizPoints : null,
            'graded' => $graded,
        ];
    }
}
