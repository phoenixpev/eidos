<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum OversizePolicy: string
{
    case Reject = 'reject';
    case Allow = 'allow';
    case Quarantine = 'quarantine';
}
