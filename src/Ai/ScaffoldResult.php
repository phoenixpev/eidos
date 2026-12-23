<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

final readonly class ScaffoldResult
{
    /**
     * @param  array<string, mixed>  $blueprint
     */
    public function __construct(
        public array $blueprint,
        public ?string $model = null,
    ) {}

    /**
     * @return array{blueprint: array<string, mixed>, model: string|null}
     */
    public function toArray(): array
    {
        return [
            'blueprint' => $this->blueprint,
            'model' => $this->model,
        ];
    }
}
