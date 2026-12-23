<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Observability;

final readonly class LookupResolved
{
    public function __construct(
        public string $formKey,
        public string $field,
        public string $providerClass,
        public int $durationMs,
        public bool $error = false,
    ) {}
}
