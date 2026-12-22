<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

enum DsrType: string
{
    case Access = 'access';
    case Erasure = 'erasure';
}
