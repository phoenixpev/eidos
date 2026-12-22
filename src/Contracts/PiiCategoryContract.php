<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Privacy\Sensitivity;

interface PiiCategoryContract
{
    public function key(): string;

    public function sensitivity(): Sensitivity;

    public function label(): string;
}
