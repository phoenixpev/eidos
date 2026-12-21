<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface ProvidesFakeData
{
    /**
     * Generate a deterministic fake sample value for this field using the given seed.
     *
     * @param  array<string, mixed>  $context
     */
    public function generateFakeValue(int $seed, array $context = []): mixed;
}
