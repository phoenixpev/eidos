<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

final readonly class ClassificationResult
{
    /**
     * @param  list<array{value: int|string, confidence: float}>  $suggestions
     */
    public function __construct(
        public array $suggestions,
        public ?string $model = null,
    ) {}

    /**
     * @return array{suggestions: list<array{value: int|string, confidence: float}>, model: string|null}
     */
    public function toArray(): array
    {
        return [
            'suggestions' => $this->suggestions,
            'model' => $this->model,
        ];
    }
}
