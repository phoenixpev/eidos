<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface HasDescription
{
    public function getDescription(): ?string;
}
