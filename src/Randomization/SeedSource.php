<?php

declare(strict_types=1);

namespace Eidos\Forms\Randomization;

enum SeedSource: string
{
    case PerRespondent = 'per_respondent';
    case PerAttempt = 'per_attempt';
    case Fixed = 'fixed';
    case Disabled = 'disabled';
}
