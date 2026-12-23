<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum UploadSessionStatus: string
{
    case Active = 'active';
    case Completing = 'completing';
    case Completed = 'completed';
    case Aborted = 'aborted';
    case Expired = 'expired';
    case Failed = 'failed';

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Active => [self::Completing, self::Aborted, self::Expired, self::Failed],
            self::Completing => [self::Active, self::Completed, self::Failed, self::Aborted],
            self::Completed, self::Aborted, self::Expired, self::Failed => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Completed, self::Aborted, self::Expired, self::Failed => true,
            self::Active, self::Completing => false,
        };
    }
}
