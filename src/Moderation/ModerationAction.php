<?php

declare(strict_types=1);

namespace Eidos\Forms\Moderation;

enum ModerationAction: string
{
    case Warn = 'warn';
    case Block = 'block';
    case Flag = 'flag';
    case Redact = 'redact';

    /**
     * Precedence ranking: block > redact > flag > warn.
     */
    public function precedence(): int
    {
        return match ($this) {
            self::Warn => 1,
            self::Flag => 2,
            self::Redact => 3,
            self::Block => 4,
        };
    }

    public static function strongest(self $first, self $second): self
    {
        return $second->precedence() > $first->precedence() ? $second : $first;
    }
}
