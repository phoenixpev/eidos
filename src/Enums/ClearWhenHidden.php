<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum ClearWhenHidden: string
{
    case OnHidden = 'on_hidden';
    case OnHiddenContainer = 'on_hidden_container';
    case OnSubmit = 'on_submit';
    case Never = 'never';
}
