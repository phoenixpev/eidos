<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum TreeStoreStrategy: string
{
    case Leaves = 'leaves';
    case Ancestors = 'ancestors';
    case All = 'all';
}
