<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

enum BotProtectionMode: string
{
    case Token = 'token';
    case Clearance = 'clearance';
    case Off = 'off';
}
