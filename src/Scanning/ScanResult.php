<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use Eidos\Forms\Enums\ScanStatus;

final readonly class ScanResult
{
    /** @var list<string> */
    public array $signatures;

    /**
     * @param  list<string>  $signatures
     */
    public function __construct(
        public ScanStatus $status,
        array $signatures = [],
        public ?string $engine = null,
        public ?string $engineVersion = null,
        public ?string $reason = null,
    ) {
        $this->signatures = array_values($signatures);
    }

    public static function clean(?string $engine = null, ?string $engineVersion = null): self
    {
        return new self(
            status: ScanStatus::Clean,
            engine: $engine,
            engineVersion: $engineVersion,
        );
    }

    /**
     * @param  list<string>  $signatures
     */
    public static function infected(array $signatures, ?string $engine = null, ?string $engineVersion = null): self
    {
        return new self(
            status: ScanStatus::Infected,
            signatures: $signatures,
            engine: $engine,
            engineVersion: $engineVersion,
        );
    }

    public static function error(string $reason, ?string $engine = null, ?string $engineVersion = null): self
    {
        return new self(
            status: ScanStatus::Error,
            engine: $engine,
            engineVersion: $engineVersion,
            reason: $reason,
        );
    }

    public static function unscannable(string $reason, ?string $engine = null, ?string $engineVersion = null): self
    {
        return new self(
            status: ScanStatus::Unscannable,
            engine: $engine,
            engineVersion: $engineVersion,
            reason: $reason,
        );
    }

    public static function skipped(?string $engine = null, ?string $reason = null): self
    {
        return new self(
            status: ScanStatus::Skipped,
            engine: $engine,
            reason: $reason,
        );
    }

    public function isClean(): bool
    {
        return $this->status === ScanStatus::Clean;
    }

    public function isInfected(): bool
    {
        return $this->status === ScanStatus::Infected;
    }

    public function isError(): bool
    {
        return $this->status === ScanStatus::Error;
    }

    public function isUnscannable(): bool
    {
        return $this->status === ScanStatus::Unscannable;
    }

    public function isSkipped(): bool
    {
        return $this->status === ScanStatus::Skipped;
    }
}
