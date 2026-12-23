<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum ScanStatus: string
{
    case Clean = 'clean';
    case Infected = 'infected';
    case Error = 'error';
    case Unscannable = 'unscannable';
    case Skipped = 'skipped';
}
