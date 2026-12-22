<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

enum BotOutcome: string
{
    case Pass = 'pass';
    case Fail = 'fail';
    case Challenge = 'challenge';
    case Error = 'error';
    case Skipped = 'skipped';
}
