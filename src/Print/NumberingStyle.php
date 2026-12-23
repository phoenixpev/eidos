<?php

declare(strict_types=1);

namespace Eidos\Forms\Print;

enum NumberingStyle: string
{
    case None = 'none';
    case Flat = 'flat';
    case Hierarchical = 'hierarchical';
}
