<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

enum TimerStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Paused = 'paused';
    case Expired = 'expired';
    case Committed = 'committed';
    case Submitted = 'submitted';
}
