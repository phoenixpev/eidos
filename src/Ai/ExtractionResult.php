<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

final readonly class ExtractionResult
{
    /**
     * @param  array<string, array{value: mixed, confidence: float}>  $values
     */
    public function __construct(
        public array $values,
        public ?string $model = null,
    ) {}

    /**
     * @return array{values: array<string, array{value: mixed, confidence: float}>, model: string|null}
     */
    public function toArray(): array
    {
        return [
            'values' => $this->values,
            'model' => $this->model,
        ];
    }
}
