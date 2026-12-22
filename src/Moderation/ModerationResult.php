<?php

declare(strict_types=1);

namespace Eidos\Forms\Moderation;

final readonly class ModerationResult
{
    /**
     * @param  list<ModerationFlag>  $flags
     */
    public function __construct(
        public array $flags,
        public bool $error = false,
        public ?string $errorReason = null,
        public int $latencyMs = 0,
    ) {}

    public static function clean(int $latencyMs = 0): self
    {
        return new self(flags: [], latencyMs: max(0, $latencyMs));
    }

    public static function failed(string $reason, int $latencyMs = 0): self
    {
        return new self(
            flags: [],
            error: true,
            errorReason: $reason,
            latencyMs: max(0, $latencyMs),
        );
    }
}
