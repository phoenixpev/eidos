<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Support;

final class CustomPrefixSanitizer
{
    public function __invoke(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return 'pre_'.$value;
    }
}
