<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

enum IdempotencyClaimStatus: string
{
    case Claimed = 'claimed';
    case Completed = 'completed';
    case InProgress = 'in_progress';
    case Mismatch = 'mismatch';
}
