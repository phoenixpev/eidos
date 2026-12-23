<?php

declare(strict_types=1);

namespace Eidos\Forms\Media;

final readonly class AnnotatedImageValue
{
    /**
     * @param  array<string, mixed>  $layer
     */
    public function __construct(
        public mixed $original,
        public mixed $annotated,
        public array $layer,
        public bool $redacted = false,
    ) {}

    /**
     * @return array{original: mixed, annotated: mixed, layer: array<string, mixed>, redacted: bool}
     */
    public function toArray(): array
    {
        return [
            'original' => $this->original,
            'annotated' => $this->annotated,
            'layer' => $this->layer,
            'redacted' => $this->redacted,
        ];
    }
}
