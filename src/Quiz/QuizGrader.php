<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

use Closure;
use Eidos\Forms\Contracts\QuestionGraderContract;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Engine\Numbers;
use Eidos\Forms\Engine\PortableRegex;
use Eidos\Forms\Engine\Values;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;

final class QuizGrader
{
    public const DEFAULT_SCORE_FORMULA = 'iif($quiz.max > 0, round($quiz.raw / $quiz.max * 100, 2), 0)';

    public function __construct(
        private readonly FormulaEvaluator $formulas = new FormulaEvaluator,
        private readonly ?Container $container = null,
    ) {}

    /**
     * Grade a single question answer against its server-only QuestionKey.
     */
    public function gradeQuestion(
        mixed $answer,
        QuestionKey $key,
        QuestionContext $context,
        bool $allowNegative = false,
        string $kind = 'single',
    ): Grade {
        if ($key->ungraded) {
            return Grade::of(0.0, 0.0, QuizOutcome::Unanswered);
        }

        $max = max(0.0, $key->points);

        if ($this->isBlankAnswer($answer)) {
            return Grade::of(0.0, $max, QuizOutcome::Unanswered);
        }

        if ($key->grader !== null) {
            $grade = $this->invokeCustomGrader($key->grader, $answer, $context);
            $awarded = $allowNegative ? $grade->awarded : max(0.0, $grade->awarded);

            return Grade::of(
                awarded: Numbers::round($awarded, 2) ?? 0.0,
                max: Numbers::round($grade->max, 2) ?? 0.0,
                outcome: $grade->outcome,
            );
        }

        $grade = match ($kind) {
            'multi' => $this->gradeMultiChoice($answer, $key, $max, $allowNegative),
            'ranking' => $this->gradeRanking($answer, $key, $max, $allowNegative),
            'matrix' => $this->gradeMatrix($answer, $key, $max, $allowNegative),
            default => $this->gradeSingle($answer, $key, $max, $allowNegative),
        };

        return Grade::of(
            awarded: Numbers::round($grade->awarded, 2) ?? 0.0,
            max: Numbers::round($grade->max, 2) ?? 0.0,
            outcome: $grade->outcome,
        );
    }

    /**
     * Compute aggregate `$quiz` metrics and evaluate the configured score formula (server-only).
     *
     * @param  list<array{path: string, section: string|null, grade: Grade, answered: bool}>  $gradedItems
     * @return array{
     *     raw: float,
     *     max: float,
     *     percent: float,
     *     passed: bool|null,
     *     metrics: array{
     *         raw: float,
     *         max: float,
     *         answered: int,
     *         count: int,
     *         points: array<string, float>,
     *         max_points: array<string, float>,
     *         correct: array<string, float>,
     *         section: array<string, array{raw: float, max: float}>,
     *     },
     * }
     */
    public function score(
        array $gradedItems,
        QuizConfig $config,
        string $formKey,
        ?string $attemptId = null,
    ): array {
        $raw = 0.0;
        $max = 0.0;
        $answered = 0;
        $count = count($gradedItems);

        /** @var array<string, float> $points */
        $points = [];
        /** @var array<string, float> $maxPoints */
        $maxPoints = [];
        /** @var array<string, float> $correct */
        $correct = [];
        /** @var array<string, array{raw: float, max: float}> $sections */
        $sections = [];

        foreach ($gradedItems as $item) {
            $path = $item['path'];
            $grade = $item['grade'];
            $raw += $grade->awarded;
            $max += $grade->max;
            if ($item['answered']) {
                $answered++;
            }

            $points[$path] = $grade->awarded;
            $maxPoints[$path] = $grade->max;
            $correct[$path] = $grade->max > 0.0
                ? (Numbers::round($grade->awarded / $grade->max, 4) ?? 0.0)
                : ($grade->outcome === QuizOutcome::Correct ? 1.0 : 0.0);

            $section = $item['section'];
            if ($section !== null && $section !== '') {
                if (! isset($sections[$section])) {
                    $sections[$section] = ['raw' => 0.0, 'max' => 0.0];
                }
                $sections[$section]['raw'] = Numbers::round($sections[$section]['raw'] + $grade->awarded, 2) ?? 0.0;
                $sections[$section]['max'] = Numbers::round($sections[$section]['max'] + $grade->max, 2) ?? 0.0;
            }
        }

        $rawRounded = Numbers::round($raw, 2) ?? 0.0;
        $maxRounded = Numbers::round($max, 2) ?? 0.0;

        $metrics = [
            'raw' => $rawRounded,
            'max' => $maxRounded,
            'answered' => $answered,
            'count' => $count,
            'points' => $points,
            'max_points' => $maxPoints,
            'correct' => $correct,
            'section' => $sections,
        ];

        $formula = $config->scoreFormula !== null && trim($config->scoreFormula) !== ''
            ? $config->scoreFormula
            : self::DEFAULT_SCORE_FORMULA;

        $evalContext = new EvaluationContext(
            computed: [QuizFormulaNamespace::COMPUTED_KEY => $metrics],
            allowServerOnly: true,
            namespaceResolvers: [
                'quiz' => QuizFormulaNamespace::makeResolver($metrics),
            ],
        );

        $computed = $this->formulas->evaluateV2($formula, $evalContext);
        $percentNumber = Values::toNumber($computed);

        if ($percentNumber === null) {
            if (function_exists('logger')) {
                Log::warning('Quiz score formula returned null; falling back to 0.', [
                    'form_key' => $formKey,
                    'attempt_id' => $attemptId,
                ]);
            }
            $percent = 0.0;
        } else {
            $percent = Numbers::round($percentNumber, 2) ?? 0.0;
        }

        $passed = $config->passMark !== null
            ? $percent >= $config->passMark
            : null;

        return [
            'raw' => $rawRounded,
            'max' => $maxRounded,
            'percent' => $percent,
            'passed' => $passed,
            'metrics' => $metrics,
        ];
    }

    public function shouldReveal(
        QuizConfig $config,
        bool $isCheck = false,
        bool $isSubmitted = false,
        ?bool $passed = null,
        ?int $attemptsRemaining = null,
    ): bool {
        return match ($config->reveal) {
            AnswerReveal::Never => false,
            AnswerReveal::AfterCheck => $isCheck || $isSubmitted,
            AnswerReveal::AfterSubmit => $isSubmitted,
            AnswerReveal::AfterPass => $isSubmitted && $passed === true,
            AnswerReveal::AfterAttemptsExhausted => $isSubmitted && $attemptsRemaining === 0,
            AnswerReveal::AfterClose => $isSubmitted && $config->formClosed,
        };
    }

    private function gradeSingle(mixed $answer, QuestionKey $key, float $max, bool $allowNegative): Grade
    {
        $match = $key->match ?? AnswerMatch::exact();
        $expectedList = (is_array($key->correct) && array_is_list($key->correct))
            ? $key->correct
            : [$key->correct];

        $isMatch = false;
        foreach ($expectedList as $expected) {
            if ($this->matchesSingle($answer, $expected, $match)) {
                $isMatch = true;
                break;
            }
        }

        if ($isMatch) {
            return Grade::of($max, $max, QuizOutcome::Correct);
        }

        $awarded = -$key->penalty;
        if (! $allowNegative) {
            $awarded = max(0.0, $awarded);
        }

        return Grade::of($awarded, $max, QuizOutcome::Incorrect);
    }

    private function gradeMultiChoice(mixed $answer, QuestionKey $key, float $max, bool $allowNegative): Grade
    {
        $expectedList = is_array($key->correct) ? array_values($key->correct) : [$key->correct];
        $selectedList = is_array($answer) ? array_values($answer) : [$answer];

        $expectedSet = $this->canonicalUniqueStrings($expectedList);
        $selectedSet = $this->canonicalUniqueStrings($selectedList);
        $keySize = count($expectedSet);

        if ($key->multiChoiceScoring === MultiChoiceScoring::AllOrNothing) {
            $exact = count($expectedSet) === count($selectedSet)
                && array_diff($expectedSet, $selectedSet) === [];

            if ($exact) {
                return Grade::of($max, $max, QuizOutcome::Correct);
            }

            $awarded = $allowNegative ? -$key->penalty : max(0.0, -$key->penalty);

            return Grade::of($awarded, $max, QuizOutcome::Incorrect);
        }

        if ($keySize === 0) {
            return Grade::of(0.0, $max, QuizOutcome::Incorrect);
        }

        $correctSelected = count(array_intersect($selectedSet, $expectedSet));
        $incorrectSelected = count(array_diff($selectedSet, $expectedSet));

        if ($key->multiChoiceScoring === MultiChoiceScoring::PartialCredit) {
            $ratio = max(0.0, ($correctSelected - $incorrectSelected) / $keySize);
            $awarded = $max * $ratio;
        } else {
            // PerOption: +points/keySize per correct selection, -points/keySize per incorrect, floored at 0.
            $perOption = $max / $keySize;
            $awarded = max(0.0, ($correctSelected * $perOption) - ($incorrectSelected * $perOption));
        }

        $outcome = match (true) {
            $correctSelected === $keySize && $incorrectSelected === 0 => QuizOutcome::Correct,
            $awarded <= 0.0 => QuizOutcome::Incorrect,
            default => QuizOutcome::Partial,
        };

        return Grade::of($awarded, $max, $outcome);
    }

    private function gradeRanking(mixed $answer, QuestionKey $key, float $max, bool $allowNegative): Grade
    {
        if (! is_array($answer) || ! array_is_list($answer) || ! is_array($key->correct) || ! array_is_list($key->correct)) {
            $awarded = $allowNegative ? -$key->penalty : max(0.0, -$key->penalty);

            return Grade::of($awarded, $max, QuizOutcome::Incorrect);
        }

        $expected = array_values($key->correct);
        $actual = array_values($answer);
        $n = count($expected);

        if ($key->rankingScoring === RankingScoring::ExactOrder) {
            $match = $n === count($actual);
            if ($match) {
                for ($i = 0; $i < $n; $i++) {
                    if (! Values::eq($actual[$i], $expected[$i])) {
                        $match = false;
                        break;
                    }
                }
            }

            if ($match) {
                return Grade::of($max, $max, QuizOutcome::Correct);
            }

            $awarded = $allowNegative ? -$key->penalty : max(0.0, -$key->penalty);

            return Grade::of($awarded, $max, QuizOutcome::Incorrect);
        }

        if ($n === 0) {
            return Grade::of(0.0, $max, QuizOutcome::Incorrect);
        }

        $correctPositions = 0;
        for ($i = 0; $i < $n; $i++) {
            if (array_key_exists($i, $actual) && Values::eq($actual[$i], $expected[$i])) {
                $correctPositions++;
            }
        }

        $awarded = $max * ($correctPositions / $n);
        $outcome = match (true) {
            $correctPositions === $n && count($actual) === $n => QuizOutcome::Correct,
            $correctPositions === 0 => QuizOutcome::Incorrect,
            default => QuizOutcome::Partial,
        };

        return Grade::of($awarded, $max, $outcome);
    }

    private function gradeMatrix(mixed $answer, QuestionKey $key, float $max, bool $allowNegative): Grade
    {
        if (! is_array($key->correct) || $key->correct === [] || ! is_array($answer)) {
            $awarded = $allowNegative ? -$key->penalty : max(0.0, -$key->penalty);

            return Grade::of($awarded, $max, QuizOutcome::Incorrect);
        }

        $expectedRows = $key->correct;
        $actualMap = $this->normalizeMatrixAnswer($answer);
        $totalRows = count($expectedRows);
        $matchedRows = 0;

        foreach ($expectedRows as $rowKey => $expectedValue) {
            $rowKeyStr = (string) $rowKey;
            if (! array_key_exists($rowKeyStr, $actualMap)) {
                continue;
            }
            if (Values::eq($actualMap[$rowKeyStr], $expectedValue)) {
                $matchedRows++;
            }
        }

        if ($matchedRows === $totalRows) {
            return Grade::of($max, $max, QuizOutcome::Correct);
        }

        if ($matchedRows === 0) {
            $awarded = $allowNegative ? -$key->penalty : max(0.0, -$key->penalty);

            return Grade::of($awarded, $max, QuizOutcome::Incorrect);
        }

        return Grade::of($max * ($matchedRows / $totalRows), $max, QuizOutcome::Partial);
    }

    private function matchesSingle(mixed $answer, mixed $expected, AnswerMatch $match): bool
    {
        return match ($match->mode) {
            'numeric' => $this->matchesNumeric($answer, $expected, $match->tolerance),
            'case_insensitive' => $this->matchesCaseInsensitive($answer, $expected),
            'regex' => is_string($answer) && $match->pattern !== null
                && PortableRegex::matches($match->pattern, $answer, $match->flags),
            default => Values::eq($answer, $expected),
        };
    }

    private function matchesNumeric(mixed $answer, mixed $expected, float $tolerance): bool
    {
        $a = Values::toNumber($answer);
        $b = Values::toNumber($expected);
        if ($a === null || $b === null) {
            return false;
        }

        return abs($a - $b) <= $tolerance;
    }

    private function matchesCaseInsensitive(mixed $answer, mixed $expected): bool
    {
        if (! is_scalar($answer) || ! is_scalar($expected)) {
            return false;
        }

        $normA = $this->normalizeText((string) $answer);
        $normB = $this->normalizeText((string) $expected);

        return $normA === $normB;
    }

    private function normalizeText(string $value): string
    {
        $trimmed = Values::trimString($value);
        $squished = preg_replace('/\s+/u', ' ', $trimmed);

        return mb_strtolower(is_string($squished) ? $squished : $trimmed, 'UTF-8');
    }

    /**
     * @param  Closure|class-string<QuestionGraderContract>|QuestionGraderContract  $grader
     */
    private function invokeCustomGrader(Closure|string|QuestionGraderContract $grader, mixed $answer, QuestionContext $context): Grade
    {
        if ($grader instanceof Closure) {
            $grade = $grader($answer, $context);
            if (! $grade instanceof Grade) {
                throw new \UnexpectedValueException('Custom quiz grader closure must return a Grade instance.');
            }

            return $grade;
        }

        if ($grader instanceof QuestionGraderContract) {
            return $grader->grade($answer, $context);
        }

        $instance = $this->container !== null
            ? $this->container->make($grader)
            : new $grader;

        if (! $instance instanceof QuestionGraderContract) {
            throw new \UnexpectedValueException("Question grader [{$grader}] must implement QuestionGraderContract.");
        }

        return $instance->grade($answer, $context);
    }

    /**
     * @param  list<mixed>  $values
     * @return list<string>
     */
    private function canonicalUniqueStrings(array $values): array
    {
        $set = [];
        foreach ($values as $value) {
            $str = Values::canonicalString($value);
            if ($str !== '' && ! in_array($str, $set, true)) {
                $set[] = $str;
            }
        }

        return $set;
    }

    /**
     * @param  array<mixed>  $answer
     * @return array<string, mixed>
     */
    private function normalizeMatrixAnswer(array $answer): array
    {
        if (! array_is_list($answer)) {
            $map = [];
            foreach ($answer as $key => $val) {
                $map[(string) $key] = $val;
            }

            return $map;
        }

        $map = [];
        foreach ($answer as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rowKey = $row['key'] ?? $row['_rowKey'] ?? null;
            if (! is_string($rowKey) || $rowKey === '') {
                continue;
            }
            if (array_key_exists('value', $row)) {
                $map[$rowKey] = $row['value'];
            } else {
                $filtered = [];
                foreach ($row as $k => $v) {
                    if ($k !== 'key' && $k !== '_rowKey' && $k !== 'label') {
                        $filtered[(string) $k] = $v;
                    }
                }
                $map[$rowKey] = count($filtered) === 1 ? reset($filtered) : $filtered;
            }
        }

        return $map;
    }

    private function isBlankAnswer(mixed $answer): bool
    {
        if ($answer === null) {
            return true;
        }

        if (is_string($answer)) {
            return Values::trimString($answer) === '';
        }

        if (is_array($answer)) {
            return $answer === [];
        }

        return false;
    }
}
