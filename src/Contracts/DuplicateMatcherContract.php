<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface DuplicateMatcherContract
{
    public function normalize(string $field, mixed $value): mixed;

    /**
     * Compute similarity in [0.0, 1.0] between two normalized value maps.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public function similarity(array $a, array $b): float;
}
