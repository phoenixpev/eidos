<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Autosave;

use Carbon\CarbonImmutable;
use DateTimeInterface;

final readonly class AutosaveRecord
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $id,
        public string $scopeHash,
        public string $formKey,
        public string $ownerKey,
        public ?string $subjectId,
        public ?string $tenantId,
        public int $version,
        public ?string $lastActiveStep,
        public ?string $clientTabId,
        public array $payload,
        public ?CarbonImmutable $expiresAt,
        public CarbonImmutable $savedAt,
    ) {}

    /**
     * @return array{
     *     id: string,
     *     scopeHash: string,
     *     formKey: string,
     *     ownerKey: string,
     *     subjectId: string|null,
     *     tenantId: string|null,
     *     version: int,
     *     lastActiveStep: string|null,
     *     clientTabId: string|null,
     *     payload: array<string, mixed>,
     *     expiresAt: string|null,
     *     savedAt: string
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'scopeHash' => $this->scopeHash,
            'formKey' => $this->formKey,
            'ownerKey' => $this->ownerKey,
            'subjectId' => $this->subjectId,
            'tenantId' => $this->tenantId,
            'version' => $this->version,
            'lastActiveStep' => $this->lastActiveStep,
            'clientTabId' => $this->clientTabId,
            'payload' => $this->payload,
            'expiresAt' => $this->expiresAt?->setTimezone('UTC')->format(DateTimeInterface::ATOM),
            'savedAt' => $this->savedAt->setTimezone('UTC')->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawPayload = $data['payload'] ?? [];
        /** @var array<string, mixed> $payload */
        $payload = is_array($rawPayload) ? $rawPayload : [];

        return new self(
            id: self::stringValue($data['id'] ?? ''),
            scopeHash: self::stringValue($data['scopeHash'] ?? ''),
            formKey: self::stringValue($data['formKey'] ?? ''),
            ownerKey: self::stringValue($data['ownerKey'] ?? ''),
            subjectId: self::nullableStringValue($data['subjectId'] ?? null),
            tenantId: self::nullableStringValue($data['tenantId'] ?? null),
            version: is_int($data['version'] ?? null) ? $data['version'] : (is_numeric($data['version'] ?? null) ? (int) $data['version'] : 1),
            lastActiveStep: self::nullableStringValue($data['lastActiveStep'] ?? null),
            clientTabId: self::nullableStringValue($data['clientTabId'] ?? null),
            payload: $payload,
            expiresAt: self::parseUtcNullable($data['expiresAt'] ?? null),
            savedAt: self::parseUtcNullable($data['savedAt'] ?? null) ?? CarbonImmutable::now('UTC'),
        );
    }

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        $reference = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');

        return $this->expiresAt->setTimezone('UTC')->lessThanOrEqualTo($reference);
    }

    private static function stringValue(mixed $value): string
    {
        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : '');
    }

    private static function nullableStringValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : null);
    }

    private static function parseUtcNullable(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC');
        }

        if (is_string($value) && $value !== '') {
            return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC');
        }

        return null;
    }
}
