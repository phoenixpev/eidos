<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

enum ServerConditionPending: string
{
    case KeepLast = 'keep_last';
    case AssumeTrue = 'assume_true';
    case AssumeFalse = 'assume_false';
}
