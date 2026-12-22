<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

enum SheetsValueInput: string
{
    case Raw = 'RAW';
    case UserEntered = 'USER_ENTERED';
}
