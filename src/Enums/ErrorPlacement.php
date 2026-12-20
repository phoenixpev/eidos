<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum ErrorPlacement: string
{
    case Inline = 'inline';
    case Tooltip = 'tooltip';
    case SummaryOnly = 'summary_only';
}
