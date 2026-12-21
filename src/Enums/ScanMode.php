<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum ScanMode: string
{
    case Auto = 'auto';
    case Sync = 'sync';
    case Async = 'async';
}
