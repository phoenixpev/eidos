<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

enum FullBehavior: string
{
    case Disable = 'disable';
    case Waitlist = 'waitlist';
    case Hide = 'hide';
}
