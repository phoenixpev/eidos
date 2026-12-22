<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

final readonly class WireNormalizationFailure
{
    /**
     * @param  array<string, int|float|string>  $replace
     */
    public function __construct(
        public string $messageKey,
        public array $replace = [],
        public mixed $original = null,
    ) {}
}
