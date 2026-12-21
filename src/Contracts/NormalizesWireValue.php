<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface NormalizesWireValue
{
    public function normalizeWireValue(mixed $value): mixed;
}
