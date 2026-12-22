<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum DurationStorage: string
{
    case Seconds = 'seconds';
    case Iso8601 = 'iso8601';
}
