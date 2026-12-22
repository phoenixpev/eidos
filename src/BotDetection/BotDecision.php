<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

enum BotDecision: string
{
    case Allow = 'allow';
    case Challenge = 'challenge';
    case Block = 'block';
}
