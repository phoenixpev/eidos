<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Telemetry;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Eidos\Forms\Enums\TelemetryEventType;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class TelemetryEvent
{
    public const MAX_FORM_KEY_LENGTH = 120;

    public const MAX_STEP_NAME_LENGTH = 120;

    public const MAX_FIELD_PATH_LENGTH = 180;

    public const MAX_RULE_NAME_LENGTH = 64;

    public const MAX_SESSION_HASH_LENGTH = 64;

    public const MAX_DURATION_MS = 86_400_000;

    public string $formKey;

    public TelemetryEventType $eventType;

    public int $formVersion;

    public ?string $tenantId;

    public ?string $stepName;

    public ?string $fieldPath;

    public ?string $ruleName;

    public ?int $durationMs;

    public ?string $sessionHash;

    public DateTimeImmutable $occurredAt;

    /**
     * @throws InvalidTenantContextException
     */
    public function __construct(
        string $formKey,
        TelemetryEventType $eventType,
        int $formVersion = 1,
        ?string $tenantId = null,
        ?string $stepName = null,
        ?string $fieldPath = null,
        ?string $ruleName = null,
        ?int $durationMs = null,
        ?string $sessionHash = null,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        $this->formKey = self::sanitizeRequired($formKey, self::MAX_FORM_KEY_LENGTH);
        $this->eventType = $eventType;
        $this->formVersion = max(1, $formVersion);
        $this->tenantId = TenantContext::normalize($tenantId);
        $this->stepName = self::sanitizeOptional($stepName, self::MAX_STEP_NAME_LENGTH);
        $this->fieldPath = self::sanitizeOptional($fieldPath, self::MAX_FIELD_PATH_LENGTH);
        $this->ruleName = self::sanitizeOptional($ruleName, self::MAX_RULE_NAME_LENGTH);
        $this->durationMs = $durationMs !== null
            ? max(0, min(self::MAX_DURATION_MS, $durationMs))
            : null;
        $this->sessionHash = self::sanitizeOptional($sessionHash, self::MAX_SESSION_HASH_LENGTH);
        $this->occurredAt = $occurredAt !== null
            ? $occurredAt->setTimezone(new DateTimeZone('UTC'))
            : CarbonImmutable::now('UTC');
    }

    public static function hashSession(string $sessionId, string $salt): string
    {
        if ($salt === '') {
            throw new InvalidArgumentException('Telemetry session hash salt must not be empty.');
        }

        return hash_hmac('sha256', $sessionId, $salt);
    }

    private static function sanitizeRequired(string $value, int $maxLength): string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', '', $value);
        $trimmed = trim($cleaned ?? '');

        return Str::substr($trimmed, 0, $maxLength);
    }

    private static function sanitizeOptional(?string $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        $sanitized = self::sanitizeRequired($value, $maxLength);

        return $sanitized !== '' ? $sanitized : null;
    }
}
