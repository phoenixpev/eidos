<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum ErrorDisplayStrategy: string
{
    case First = 'first';
    case All = 'all';
}
