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
}
