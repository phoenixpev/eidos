<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

enum BotErrorKind: string
{
    case Unavailable = 'unavailable';
    case Misconfigured = 'misconfigured';
    case OverQuota = 'over_quota';
    case CircuitOpen = 'circuit_open';
}
