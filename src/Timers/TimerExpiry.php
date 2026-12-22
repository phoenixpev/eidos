<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

enum TimerExpiry: string
{
    case AutoSubmit = 'auto_submit';
    case Lock = 'lock';
    case WarnOnly = 'warn_only';
    case LockAndAdvance = 'lock_and_advance';
}
