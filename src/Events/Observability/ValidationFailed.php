<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Observability;

final readonly class ValidationFailed
{
    /**
     * @param  array<string, list<string>>  $failures  Normalized field path => list of rule names (never values or custom messages).
     */
    public function __construct(
        public string $formKey,
        public int $version,
        public string $transport,
        public bool $precognitive,
        public array $failures,
    ) {}
}
