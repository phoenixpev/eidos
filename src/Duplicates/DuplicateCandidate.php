<?php

declare(strict_types=1);

namespace Eidos\Forms\Duplicates;

final readonly class DuplicateCandidate
{
    /**
     * @param  array<string, mixed>  $values  Normalized field values keyed by field path.
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string|int $key,
        public array $values,
        public ?string $label = null,
        public array $meta = [],
    ) {}
}
