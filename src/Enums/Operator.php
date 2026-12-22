<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum Operator: string
{
    case Equals = 'equals';
    case NotEquals = 'not_equals';
    case In = 'in';
    case NotIn = 'not_in';
    case Gt = 'gt';
    case Gte = 'gte';
    case Lt = 'lt';
    case Lte = 'lte';
    case Filled = 'filled';
    case Empty = 'empty';
    case IsTrue = 'is_true';
    case IsFalse = 'is_false';
    case Contains = 'contains';
    case NotContains = 'not_contains';
    case StartsWith = 'starts_with';
    case EndsWith = 'ends_with';
    case Regex = 'regex';
    case Before = 'before';
    case After = 'after';
    case OnOrBefore = 'on_or_before';
    case OnOrAfter = 'on_or_after';
    case WithinLastDays = 'within_last_days';
    case WithinNextDays = 'within_next_days';
    case Between = 'between';
    case LengthEq = 'length_eq';
    case LengthGt = 'length_gt';
    case LengthGte = 'length_gte';
    case LengthLt = 'length_lt';
    case LengthLte = 'length_lte';
}
