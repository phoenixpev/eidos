<?php

declare(strict_types=1);

namespace Eidos\Forms\Reporting;

use JsonSerializable;

final readonly class ReportingMeta implements JsonSerializable
{
    /**
     * @param  array<string, array{0: int, 1: int}>|null  $categories
     * @param  list<string|int>  $exclude
     * @param  array<int, string>|null  $points
     */
    public function __construct(
        public string $kind,
        public int $min,
        public int $max,
        public ?array $categories = null,
        public bool $reverseScored = false,
        public ?string $construct = null,
        public array $exclude = [],
        public ?array $points = null,
    ) {}

    public static function nps(): self
    {
        return new self(
            kind: 'nps',
            min: 0,
            max: 10,
            categories: [
                'detractor' => [0, 6],
                'passive' => [7, 8],
                'promoter' => [9, 10],
            ],
        );
    }

    /**
     * @param  list<string|int>  $exclude
     */
    public static function likert(
        LikertScale $scale,
        bool $reverseScored = false,
        ?string $construct = null,
        array $exclude = [],
    ): self {
        return new self(
            kind: $scale->kind(),
            min: $scale->min(),
            max: $scale->max(),
            reverseScored: $reverseScored,
            construct: $construct,
            exclude: array_values($exclude),
            points: $scale->defaultLabels(),
        );
    }

    public static function csat(LikertScale $scale = LikertScale::Csat5): self
    {
        return new self(
            kind: 'csat',
            min: $scale->min(),
            max: $scale->max(),
            categories: [
                'satisfied' => [4, 5],
            ],
            points: $scale->defaultLabels(),
        );
    }

    public static function ces(): self
    {
        return new self(
            kind: 'ces',
            min: 1,
            max: 7,
            points: LikertScale::Ces7->defaultLabels(),
        );
    }

    /**
     * @param  array<int, string>  $points
     * @param  list<string|int>  $exclude
     */
    public static function custom(
        array $points,
        int $min,
        int $max,
        string $kind = 'likert',
        bool $reverseScored = false,
        ?string $construct = null,
        array $exclude = [],
    ): self {
        return new self(
            kind: $kind,
            min: $min,
            max: $max,
            reverseScored: $reverseScored,
            construct: $construct,
            exclude: array_values($exclude),
            points: $points,
        );
    }

    public function withReverseScored(bool $reverseScored = true): self
    {
        return new self(
            kind: $this->kind,
            min: $this->min,
            max: $this->max,
            categories: $this->categories,
            reverseScored: $reverseScored,
            construct: $this->construct,
            exclude: $this->exclude,
            points: $this->points,
        );
    }

    public function withConstruct(?string $construct): self
    {
        return new self(
            kind: $this->kind,
            min: $this->min,
            max: $this->max,
            categories: $this->categories,
            reverseScored: $this->reverseScored,
            construct: $construct,
            exclude: $this->exclude,
            points: $this->points,
        );
    }

    public function withExcluded(string|int $value): self
    {
        $exclude = $this->exclude;
        if (! in_array($value, $exclude, true)) {
            $exclude[] = $value;
        }

        return new self(
            kind: $this->kind,
            min: $this->min,
            max: $this->max,
            categories: $this->categories,
            reverseScored: $this->reverseScored,
            construct: $this->construct,
            exclude: $exclude,
            points: $this->points,
        );
    }

    /**
     * @return array{
     *     kind: string,
     *     scale: array{min: int, max: int},
     *     categories?: array<string, array{0: int, 1: int}>,
     *     reverseScored: bool,
     *     construct: string|null,
     *     exclude: list<string|int>,
     * }
     */
    public function toArray(): array
    {
        $payload = [
            'kind' => $this->kind,
            'scale' => [
                'min' => $this->min,
                'max' => $this->max,
            ],
            'reverseScored' => $this->reverseScored,
            'construct' => $this->construct,
            'exclude' => $this->exclude,
        ];

        if ($this->categories !== null) {
            $payload['categories'] = $this->categories;
        }

        return $payload;
    }

    /**
     * @return array{
     *     kind: string,
     *     scale: array{min: int, max: int},
     *     categories?: array<string, array{0: int, 1: int}>,
     *     reverseScored: bool,
     *     construct: string|null,
     *     exclude: list<string|int>,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
