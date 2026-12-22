<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

final readonly class Admission
{
    public const DECISION_ALLOW = 'allow';

    public const DECISION_DEFER = 'defer';

    public const DECISION_SUPPRESS = 'suppress';

    /**
     * @param  'allow'|'defer'|'suppress'  $decision
     */
    private function __construct(
        public string $decision,
        public int $deferSeconds = 0,
        public ?string $reason = null,
    ) {}

    public static function allow(): self
    {
        return new self(self::DECISION_ALLOW);
    }

    public static function defer(int $seconds, ?string $reason = null): self
    {
        return new self(self::DECISION_DEFER, max(1, $seconds), $reason);
    }

    public static function suppress(?string $reason = null): self
    {
        return new self(self::DECISION_SUPPRESS, 0, $reason);
    }

    public function isAllowed(): bool
    {
        return $this->decision === self::DECISION_ALLOW;
    }

    public function isDeferred(): bool
    {
        return $this->decision === self::DECISION_DEFER;
    }

    public function isSuppressed(): bool
    {
        return $this->decision === self::DECISION_SUPPRESS;
    }
}
