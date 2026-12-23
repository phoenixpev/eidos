<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

enum BotFailMode: string
{
    case Open = 'open';
    case Closed = 'closed';
}
