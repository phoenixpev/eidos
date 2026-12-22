<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

use Closure;
use Eidos\Forms\Engine\EvaluationContext;

/**
 * Stateless server-only `$quiz.*` formula namespace resolver (E09 §3, E10 §5.4).
 *
 * Serves: raw, max, points.<path>, points.*, max_points.<path>, max_points.*,
 * correct.<path>, correct.*, section.<container>.raw, section.<container>.max,
 * answered, count.
 */
final class QuizFormulaNamespace
{
    public const COMPUTED_KEY = '__fb_quiz_metrics';

    /**
     * @param  array{
     *     raw: float,
     *     max: float,
     *     answered: int,
     *     count: int,
     *     points: array<string, float>,
     *     max_points: array<string, float>,
     *     correct: array<string, float>,
     *     section: array<string, array{raw: float, max: float}>,
     * }  $metrics
     * @return Closure(string): mixed
     */
    public static function makeResolver(array $metrics): Closure
    {
        return static fn (string $key): mixed => self::lookup($key, $metrics);
    }

    /**
     * Stateless handler for `FormulaEvaluator::namespace('quiz', new QuizFormulaNamespace)`.
     */
    public function resolve(string $key, EvaluationContext $context): mixed
    {
        $raw = $context->computed[self::COMPUTED_KEY] ?? null;
        if (! is_array($raw)) {
            return null;
        }

        /** @var array{raw: float, max: float, answered: int, count: int, points: array<string, float>, max_points: array<string, float>, correct: array<string, float>, section: array<string, array{raw: float, max: float}>} $raw */
        return self::lookup($key, $raw);
    }

    /**
     * @param  array{
     *     raw: float,
     *     max: float,
     *     answered: int,
     *     count: int,
     *     points: array<string, float>,
     *     max_points: array<string, float>,
     *     correct: array<string, float>,
     *     section: array<string, array{raw: float, max: float}>,
     * }  $metrics
     */
    public static function lookup(string $key, array $metrics): mixed
    {
        if ($key === 'raw') {
            return $metrics['raw'];
        }
        if ($key === 'max') {
            return $metrics['max'];
        }
        if ($key === 'answered') {
            return $metrics['answered'];
        }
        if ($key === 'count') {
            return $metrics['count'];
        }
        if ($key === 'points.*') {
            return array_values($metrics['points']);
        }
        if ($key === 'max_points.*') {
            return array_values($metrics['max_points']);
        }
        if ($key === 'correct.*') {
            return array_values($metrics['correct']);
        }

        if (str_starts_with($key, 'points.')) {
            $path = substr($key, 7);

            return $metrics['points'][$path] ?? null;
        }

        if (str_starts_with($key, 'max_points.')) {
            $path = substr($key, 11);

            return $metrics['max_points'][$path] ?? null;
        }

        if (str_starts_with($key, 'correct.')) {
            $path = substr($key, 8);

            return $metrics['correct'][$path] ?? null;
        }

        if (str_starts_with($key, 'section.')) {
            $rest = substr($key, 8);
            if (str_ends_with($rest, '.raw')) {
                $name = substr($rest, 0, -4);

                return $metrics['section'][$name]['raw'] ?? 0.0;
            }
            if (str_ends_with($rest, '.max')) {
                $name = substr($rest, 0, -4);

                return $metrics['section'][$name]['max'] ?? 0.0;
            }
        }

        return null;
    }
}
