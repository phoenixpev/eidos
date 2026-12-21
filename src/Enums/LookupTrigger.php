<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum LookupTrigger: string
{
    case ActionButton = 'action_button';
    case OnBlur = 'on_blur';
    case DebouncedChange = 'debounced_change';
}
