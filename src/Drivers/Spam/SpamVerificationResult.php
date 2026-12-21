<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Spam;

final readonly class SpamVerificationResult
{
    public function __construct(
        public bool $passed,
        public string $driver,
        public ?string $reasonCode = null,
        public ?string $message = null,
        public ?float $score = null,
    ) {}

    public static function pass(string $driver, ?float $score = null): self
    {
        return new self(
            passed: true,
            driver: $driver,
            score: $score,
        );
    }

    public static function fail(
        string $driver,
        string $reasonCode,
        string $message,
        ?float $score = null,
    ): self {
        return new self(
            passed: false,
            driver: $driver,
            reasonCode: $reasonCode,
            message: $message,
            score: $score,
        );
    }
}
