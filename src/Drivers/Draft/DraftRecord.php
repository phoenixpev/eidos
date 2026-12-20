<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Draft;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use stdClass;

final readonly class DraftRecord
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $id,
        public string $formKey,
        public string $ownerKey,
        public ?string $subjectId,
        public ?string $tenantId,
        public ?string $label,
        public int $version,
        public ?string $schemaHash,
        public ?string $lastActiveStep,
        public array $payload,
        public ?CarbonImmutable $expiresAt,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {}

    /**
     * @return array{id: string, label: string|null, version: int, lastActiveStep: string|null, updatedAt: string}
     */
    public function toSummary(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'version' => $this->version,
            'lastActiveStep' => $this->lastActiveStep,
            'updatedAt' => $this->updatedAt->setTimezone('UTC')->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * Serialize the draft record for HTTP API JSON responses (omitting internal scope fields).
     *
     * @param  array<string, mixed>|null  $values
     * @return array{
     *     id: string,
     *     label: string|null,
     *     version: int,
     *     lastActiveStep: string|null,
     *     values: array<string, mixed>|stdClass,
     *     expiresAt: string|null,
     *     createdAt: string,
     *     updatedAt: string
     * }
     */
    public function toApiArray(?array $values = null): array
    {
        $resolvedValues = $values ?? $this->payload;

        return [
            'id' => $this->id,
            'label' => $this->label,
            'version' => $this->version,
            'lastActiveStep' => $this->lastActiveStep,
            'values' => $resolvedValues === [] ? new stdClass : $resolvedValues,
            'expiresAt' => $this->expiresAt?->setTimezone('UTC')->format(DateTimeInterface::ATOM),
            'createdAt' => $this->createdAt->setTimezone('UTC')->format(DateTimeInterface::ATOM),
            'updatedAt' => $this->updatedAt->setTimezone('UTC')->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     formKey: string,
     *     ownerKey: string,
     *     subjectId: string|null,
     *     tenantId: string|null,
     *     label: string|null,
     *     version: int,
     *     schemaHash: string|null,
     *     lastActiveStep: string|null,
     *     payload: array<string, mixed>,
     *     expiresAt: string|null,
     *     createdAt: string,
     *     updatedAt: string
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'formKey' => $this->formKey,
            'ownerKey' => $this->ownerKey,
            'subjectId' => $this->subjectId,
            'tenantId' => $this->tenantId,
            'label' => $this->label,
            'version' => $this->version,
            'schemaHash' => $this->schemaHash,
            'lastActiveStep' => $this->lastActiveStep,
            'payload' => $this->payload,
            'expiresAt' => $this->expiresAt?->setTimezone('UTC')->format(DateTimeInterface::ATOM),
            'createdAt' => $this->createdAt->setTimezone('UTC')->format(DateTimeInterface::ATOM),
            'updatedAt' => $this->updatedAt->setTimezone('UTC')->format(DateTimeInterface::ATOM),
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
            formKey: self::stringValue($data['formKey'] ?? ''),
            ownerKey: self::stringValue($data['ownerKey'] ?? ''),
            subjectId: self::nullableStringValue($data['subjectId'] ?? null),
            tenantId: self::nullableStringValue($data['tenantId'] ?? null),
            label: self::nullableStringValue($data['label'] ?? null),
            version: is_int($data['version'] ?? null) ? $data['version'] : (is_numeric($data['version'] ?? null) ? (int) $data['version'] : 1),
            schemaHash: self::nullableStringValue($data['schemaHash'] ?? null),
            lastActiveStep: self::nullableStringValue($data['lastActiveStep'] ?? null),
            payload: $payload,
            expiresAt: self::parseUtcNullable($data['expiresAt'] ?? null),
            createdAt: self::parseUtcNullable($data['createdAt'] ?? null) ?? CarbonImmutable::now('UTC'),
            updatedAt: self::parseUtcNullable($data['updatedAt'] ?? null) ?? CarbonImmutable::now('UTC'),
        );
    }

    public function matchesScope(DraftKey $key): bool
    {
        return $this->formKey === $key->formKey
            && $this->ownerKey === $key->ownerKey
            && $this->subjectId === $key->subjectIdString()
            && $this->tenantId === $key->tenantIdString();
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
