<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

enum MultiChoiceScoring: string
{
    case AllOrNothing = 'all_or_nothing';
    case PartialCredit = 'partial_credit';
    case PerOption = 'per_option';
}
