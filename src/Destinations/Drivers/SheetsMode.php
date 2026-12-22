<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

enum SheetsMode: string
{
    case Append = 'append';
    case Upsert = 'upsert';
}
