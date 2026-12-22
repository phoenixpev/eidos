<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

use InvalidArgumentException;

final readonly class RetentionAnchor
{
    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

    public const SUBMITTED_AT = 'submitted_at';

    public const LAST_ACTIVITY = 'last_activity';

    public const STATUS_ENTERED_PREFIX = 'status_entered:';

    private function __construct(
        public string $column,
        public ?string $status = null,
    ) {}

    public static function createdAt(): self
    {
        return new self(self::CREATED_AT);
    }

    public static function updatedAt(): self
    {
        return new self(self::UPDATED_AT);
    }

    public static function submittedAt(): self
    {
        return new self(self::SUBMITTED_AT);
    }

    public static function lastActivity(): self
    {
        return new self(self::LAST_ACTIVITY);
    }

    public static function statusEntered(string $status): self
    {
        $trimmed = trim($status);
        if ($trimmed === '') {
            throw new InvalidArgumentException('StatusEntered retention anchor requires a non-empty status name.');
        }

        return new self(self::STATUS_ENTERED_PREFIX.$trimmed, $trimmed);
    }

    public static function fromString(string $anchor): self
    {
        $normalized = trim($anchor);
        if (str_starts_with($normalized, self::STATUS_ENTERED_PREFIX)) {
            return self::statusEntered(substr($normalized, strlen(self::STATUS_ENTERED_PREFIX)));
        }

        return match (strtolower($normalized)) {
            self::CREATED_AT, 'createdat' => self::createdAt(),
            self::UPDATED_AT, 'updatedat' => self::updatedAt(),
            self::SUBMITTED_AT, 'submittedat' => self::submittedAt(),
            self::LAST_ACTIVITY, 'lastactivity' => self::lastActivity(),
            default => throw new InvalidArgumentException("Unknown retention anchor [{$anchor}]."),
        };
    }

    public function isStatusEntered(): bool
    {
        return $this->status !== null;
    }

    public function value(): string
    {
        return $this->column;
    }
}
