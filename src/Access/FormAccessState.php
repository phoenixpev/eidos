<?php

declare(strict_types=1);

namespace Eidos\Forms\Access;

use DateTimeInterface;

final readonly class FormAccessState
{
    /**
     * @param  array<string, mixed>  $grantClaims
     */
    public function __construct(
        public FormAccessStatus $status,
        public string $gate,
        public ?string $reason = null,
        public ?DateTimeInterface $lockedUntil = null,
        public array $grantClaims = [],
    ) {}

    /**
     * @param  array<string, mixed>  $grantClaims
     */
    public static function granted(string $gate, array $grantClaims = []): self
    {
        return new self(
            status: FormAccessStatus::Granted,
            gate: $gate,
            grantClaims: $grantClaims,
        );
    }

    public static function locked(string $gate, ?string $reason = null, ?DateTimeInterface $lockedUntil = null): self
    {
        return new self(
            status: FormAccessStatus::Locked,
            gate: $gate,
            reason: $reason,
            lockedUntil: $lockedUntil,
        );
    }

    public static function denied(string $gate, ?string $reason = null, ?DateTimeInterface $lockedUntil = null): self
    {
        return new self(
            status: FormAccessStatus::Denied,
            gate: $gate,
            reason: $reason,
            lockedUntil: $lockedUntil,
        );
    }

    public function isGranted(): bool
    {
        return $this->status === FormAccessStatus::Granted;
    }
}
