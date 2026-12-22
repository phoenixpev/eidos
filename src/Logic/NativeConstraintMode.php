<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

enum NativeConstraintMode: string
{
    case Hints = 'hints';
    case Browser = 'browser';
    case Off = 'off';
}
