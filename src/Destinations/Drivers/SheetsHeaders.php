<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

enum SheetsHeaders: string
{
    case WriteIfEmpty = 'write_if_empty';
    case None = 'none';
    case Verify = 'verify';
}
