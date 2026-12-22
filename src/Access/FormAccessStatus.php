<?php

declare(strict_types=1);

namespace Eidos\Forms\Access;

enum FormAccessStatus: string
{
    case Granted = 'granted';
    case Locked = 'locked';
    case Denied = 'denied';
}
