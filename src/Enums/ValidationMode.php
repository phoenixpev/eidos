<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum ValidationMode: string
{
    case OnSubmit = 'on_submit';
    case PerStep = 'per_step';
    case PerField = 'per_field';
    case OnBlur = 'on_blur';
    case BlurThenLive = 'blur_then_live';
}
