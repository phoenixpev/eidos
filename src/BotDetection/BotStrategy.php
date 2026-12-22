<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

enum BotStrategy: string
{
    case AnyFails = 'any_fails';
    case ScoreWeighted = 'score_weighted';
}
