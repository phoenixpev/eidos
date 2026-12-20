<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface CastContract
{
    public function toFrontend(mixed $value): mixed;

    public function fromFrontend(mixed $value): mixed;
}
