<?php

declare(strict_types=1);

namespace Eidos\Forms\Reporting;

enum LikertScale: string
{
    case Agreement5 = 'likert.agreement5';
    case Agreement7 = 'likert.agreement7';
    case Frequency5 = 'likert.frequency5';
    case Satisfaction5 = 'likert.satisfaction5';
    case Importance5 = 'likert.importance5';
    case Likelihood5 = 'likert.likelihood5';
    case Csat5 = 'csat5';
    case Ces7 = 'ces7';

    /**
     * Define a custom ordinal reporting scale.
     *
     * @param  array<int, string>  $points
     */
    public static function custom(array $points, string $kind = 'likert'): ReportingMeta
    {
        if ($points === []) {
            throw new \InvalidArgumentException('Custom Likert scale requires at least one point.');
        }

        $keys = array_keys($points);

        return ReportingMeta::custom(
            points: $points,
            min: min($keys),
            max: max($keys),
            kind: $kind,
        );
    }

    public function kind(): string
    {
        return match ($this) {
            self::Csat5 => 'csat',
            self::Ces7 => 'ces',
            default => 'likert',
        };
    }

    public function min(): int
    {
        return 1;
    }

    public function max(): int
    {
        return match ($this) {
            self::Agreement7, self::Ces7 => 7,
            default => 5,
        };
    }

    /**
     * @return array<int, string>
     */
    public function defaultLabels(): array
    {
        return match ($this) {
            self::Agreement5 => [
                1 => 'Strongly disagree',
                2 => 'Disagree',
                3 => 'Neither agree nor disagree',
                4 => 'Agree',
                5 => 'Strongly agree',
            ],
            self::Agreement7 => [
                1 => 'Strongly disagree',
                2 => 'Disagree',
                3 => 'Somewhat disagree',
                4 => 'Neither agree nor disagree',
                5 => 'Somewhat agree',
                6 => 'Agree',
                7 => 'Strongly agree',
            ],
            self::Frequency5 => [
                1 => 'Never',
                2 => 'Rarely',
                3 => 'Sometimes',
                4 => 'Often',
                5 => 'Always',
            ],
            self::Satisfaction5 => [
                1 => 'Very dissatisfied',
                2 => 'Dissatisfied',
                3 => 'Neutral',
                4 => 'Satisfied',
                5 => 'Very satisfied',
            ],
            self::Importance5 => [
                1 => 'Not at all important',
                2 => 'Slightly important',
                3 => 'Moderately important',
                4 => 'Very important',
                5 => 'Extremely important',
            ],
            self::Likelihood5 => [
                1 => 'Very unlikely',
                2 => 'Unlikely',
                3 => 'Neutral',
                4 => 'Likely',
                5 => 'Extremely likely',
            ],
            self::Csat5 => [
                1 => 'Very unsatisfied',
                2 => 'Unsatisfied',
                3 => 'Neutral',
                4 => 'Satisfied',
                5 => 'Very satisfied',
            ],
            self::Ces7 => [
                1 => 'Very difficult',
                2 => 'Difficult',
                3 => 'Somewhat difficult',
                4 => 'Neutral',
                5 => 'Somewhat easy',
                6 => 'Easy',
                7 => 'Very easy',
            ],
        };
    }
}
