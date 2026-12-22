<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum SearchMode: string
{
    case Contains = 'contains';
    case StartsWith = 'starts_with';
    case Exact = 'exact';
}
