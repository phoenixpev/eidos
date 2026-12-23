<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

enum CapacityState: string
{
    case Available = 'available';
    case Low = 'low';
    case Full = 'full';
    case Waitlist = 'waitlist';
}
