<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface ProvidesNativeConstraints
{
    /**
     * @return array<string, string|int|float|bool>
     */
    public function nativeConstraints(FieldContract $field): array;
}
