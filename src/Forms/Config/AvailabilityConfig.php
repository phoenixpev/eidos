<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms\Config;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class AvailabilityConfig
{
    public const SCOPE_GLOBAL = 'global';

    public const SCOPE_PER_USER = 'per_user';

    public const SCOPE_PER_TENANT = 'per_tenant';

    /** @var list<string> */
    public const ALLOWED_QUOTA_SCOPES = [
        self::SCOPE_GLOBAL,
        self::SCOPE_PER_USER,
        self::SCOPE_PER_TENANT,
    ];

    public ?DateTimeImmutable $opensAt;

    public ?DateTimeImmutable $closesAt;

    public ?string $closedTitle;

    public ?string $closedMessage;

    public function __construct(
        ?DateTimeImmutable $opensAt = null,
        ?DateTimeImmutable $closesAt = null,
        public ?int $maxSubmissions = null,
        public string $quotaScope = self::SCOPE_GLOBAL,
        ?string $closedTitle = null,
        ?string $closedMessage = null,
    ) {
        if (! in_array($this->quotaScope, self::ALLOWED_QUOTA_SCOPES, true)) {
            throw new InvalidArgumentException(
                "Invalid quota scope [{$this->quotaScope}]. Expected 'global', 'per_user', or 'per_tenant'.",
            );
        }

        if ($this->maxSubmissions !== null && $this->maxSubmissions < 0) {
            throw new InvalidArgumentException(
                "Invalid maxSubmissions [{$this->maxSubmissions}]. Expected null or a non-negative integer.",
            );
        }

        $normalizedOpensAt = self::toUtc($opensAt);
        $normalizedClosesAt = self::toUtc($closesAt);

        if ($normalizedOpensAt !== null && $normalizedClosesAt !== null && $normalizedClosesAt < $normalizedOpensAt) {
            throw new InvalidArgumentException(
                'Availability window closesAt must be greater than or equal to opensAt.',
            );
        }

        $this->opensAt = $normalizedOpensAt;
        $this->closesAt = $normalizedClosesAt;
        $this->closedTitle = self::normalizeOptionalText($closedTitle);
        $this->closedMessage = self::normalizeOptionalText($closedMessage);
    }

    public function withWindow(?DateTimeImmutable $opensAt = null, ?DateTimeImmutable $closesAt = null): self
    {
        return new self(
            opensAt: $opensAt,
            closesAt: $closesAt,
            maxSubmissions: $this->maxSubmissions,
            quotaScope: $this->quotaScope,
            closedTitle: $this->closedTitle,
            closedMessage: $this->closedMessage,
        );
    }

    public function withMaxSubmissions(?int $maxSubmissions, ?string $quotaScope = null): self
    {
        return new self(
            opensAt: $this->opensAt,
            closesAt: $this->closesAt,
            maxSubmissions: $maxSubmissions,
            quotaScope: $quotaScope ?? $this->quotaScope,
            closedTitle: $this->closedTitle,
            closedMessage: $this->closedMessage,
        );
    }

    public function withClosedView(?string $title = null, ?string $message = null): self
    {
        return new self(
            opensAt: $this->opensAt,
            closesAt: $this->closesAt,
            maxSubmissions: $this->maxSubmissions,
            quotaScope: $this->quotaScope,
            closedTitle: $title,
            closedMessage: $message,
        );
    }

    public function hasQuota(): bool
    {
        return $this->maxSubmissions !== null;
    }

    public function hasWindow(): bool
    {
        return $this->opensAt !== null || $this->closesAt !== null;
    }

    /**
     * @return array{title: string, message: string}|null
     */
    public function closedView(): ?array
    {
        if ($this->closedTitle === null && $this->closedMessage === null) {
            return null;
        }

        return [
            'title' => $this->closedTitle ?? 'Form unavailable',
            'message' => $this->closedMessage ?? 'This form is not currently accepting submissions.',
        ];
    }

    private static function toUtc(?DateTimeImmutable $timestamp): ?DateTimeImmutable
    {
        return $timestamp?->setTimezone(new DateTimeZone('UTC'));
    }

    private static function normalizeOptionalText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
