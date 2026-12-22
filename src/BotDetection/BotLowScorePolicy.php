<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

enum BotLowScorePolicy: string
{
    case Block = 'block';
    case Challenge = 'challenge';
    case Flag = 'flag';
}
