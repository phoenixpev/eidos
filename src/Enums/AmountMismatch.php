<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum AmountMismatch: string
{
    case Reject = 'reject';
    case RefundAndRetry = 'refund_and_retry';
}
