<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence\Media;

use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\TenantContext;

final readonly class MediaUploadMeta
{
    /**
     * @param  array<string, mixed>  $customProperties
     */
    public function __construct(
        public string $token,
        public string $ownerKey,
        public string $formId,
        public string $fieldPath,
        public string $originalName,
        public string $mime,
        public int $size,
        public string $tempDisk,
        public string $tempPath,
        public ?int $width = null,
        public ?int $height = null,
        public ?string $targetDisk = null,
        public ?string $targetDirectory = null,
        public ?string $collection = null,
        public ?string $tenantId = null,
        public array $customProperties = [],
    ) {}

    /**
     * Build upload promotion metadata from `TempUploadStore::find()` output.
     *
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $customProperties
     *
     * @throws InvalidTenantContextException
     */
    public static function fromTempMetadata(
        array $metadata,
        ?string $targetDisk = null,
        ?string $targetDirectory = null,
        ?string $collection = null,
        array $customProperties = [],
    ): self {
        $rawTenantId = $metadata['tenantId'] ?? null;
        $normalizedTenantId = is_int($rawTenantId) || is_string($rawTenantId)
            ? TenantContext::normalize($rawTenantId)
            : null;

        return new self(
            token: self::stringValue($metadata['token'] ?? ''),
            ownerKey: self::stringValue($metadata['ownerKey'] ?? ''),
            formId: self::stringValue($metadata['formId'] ?? ''),
            fieldPath: self::stringValue($metadata['fieldPath'] ?? ''),
            originalName: self::stringValue($metadata['originalName'] ?? ($metadata['name'] ?? 'upload')),
            mime: self::stringValue($metadata['mime'] ?? 'application/octet-stream'),
            size: self::nonNegativeInt($metadata['size'] ?? 0),
            tempDisk: self::stringValue($metadata['disk'] ?? 'local'),
            tempPath: self::stringValue($metadata['storedPath'] ?? ''),
            width: self::nullablePositiveInt($metadata['width'] ?? null),
            height: self::nullablePositiveInt($metadata['height'] ?? null),
            targetDisk: self::nullableNonEmptyString($targetDisk),
            targetDirectory: self::nullableNonEmptyString($targetDirectory),
            collection: self::nullableNonEmptyString($collection),
            tenantId: $normalizedTenantId,
            customProperties: $customProperties,
        );
    }

    /**
     * @return array{
     *     token: string,
     *     ownerKey: string,
     *     formId: string,
     *     fieldPath: string,
     *     originalName: string,
     *     mime: string,
     *     size: int,
     *     width: int|null,
     *     height: int|null,
     *     tempDisk: string,
     *     tempPath: string,
     *     targetDisk: string|null,
     *     targetDirectory: string|null,
     *     collection: string|null,
     *     tenantId: string|null,
     *     customProperties: array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        return [
            'token' => $this->token,
            'ownerKey' => $this->ownerKey,
            'formId' => $this->formId,
            'fieldPath' => $this->fieldPath,
            'originalName' => $this->originalName,
            'mime' => $this->mime,
            'size' => $this->size,
            'width' => $this->width,
            'height' => $this->height,
            'tempDisk' => $this->tempDisk,
            'tempPath' => $this->tempPath,
            'targetDisk' => $this->targetDisk,
            'targetDirectory' => $this->targetDirectory,
            'collection' => $this->collection,
            'tenantId' => $this->tenantId,
            'customProperties' => $this->customProperties,
        ];
    }

    private static function stringValue(mixed $value): string
    {
        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : '');
    }

    private static function nullableNonEmptyString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function nonNegativeInt(mixed $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_numeric($value)) {
            return max(0, (int) $value);
        }

        return 0;
    }

    private static function nullablePositiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_numeric($value)) {
            $int = (int) $value;

            return $int > 0 ? $int : null;
        }

        return null;
    }
}
