<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum DependencyBehavior: string
{
    case ClearAndRefetch = 'clear_and_refetch';
    case KeepValidOnly = 'keep_valid_only';
    case RefetchOnly = 'refetch_only';
}
