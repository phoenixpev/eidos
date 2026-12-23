<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum RecurrenceStorage: string
{
    case Object = 'object';
    case ICalendar = 'icalendar';
}
