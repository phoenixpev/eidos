<?php

declare(strict_types=1);

namespace Eidos\Forms\Conflicts;

enum ConflictStrategy: string
{
    case Reload = 'reload';
    case FieldMerge = 'field_merge';
}
