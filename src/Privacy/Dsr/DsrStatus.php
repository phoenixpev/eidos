<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

enum DsrStatus: string
{
    case Received = 'received';
    case Verified = 'verified';
    case Planning = 'planning';
    case Planned = 'planned';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Rejected, self::Cancelled], true);
    }
}
