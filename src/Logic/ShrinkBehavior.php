<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

enum ShrinkBehavior: string
{
    case ConfirmIfFilled = 'confirm_if_filled';
    case Silent = 'silent';
}
