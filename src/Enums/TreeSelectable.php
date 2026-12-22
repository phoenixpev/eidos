<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum TreeSelectable: string
{
    case Any = 'any';
    case LeafOnly = 'leaf_only';
}
