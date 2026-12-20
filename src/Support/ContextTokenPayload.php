<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Exceptions\InvalidContextTokenException;

final readonly class ContextTokenPayload
{
    /**
     * @param  array<string, class-string<OptionProviderContract>>  $allowedProviders
     * @param  list<string>  $allowedUploads
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public int $v,
        public string $purpose,
        public string $formClass,
        public string $formId,
        public int $version,
        public ?string $subjectType,
        public int|string|null $subjectId,
        public int|string|null $tenantId,
        public string $ownerKey,
        public string $idempotencyKey,
        public ?string $optimisticLockHash,
        public array $allowedProviders,
        public array $allowedUploads,
        public int $issuedAt,
        public int $expiresAt,
        public array $meta = [],
    ) {}

    /**
     * @return array{
     *     v: int,
     *     purpose: string,
     *     formClass: string,
     *     formId: string,
     *     version: int,
     *     subjectType: string|null,
     *     subjectId: int|string|null,
     *     tenantId: int|string|null,
     *     ownerKey: string,
     *     idempotencyKey: string,
     *     optimisticLockHash: string|null,
     *     allowedProviders: array<string, class-string<OptionProviderContract>>,
     *     allowedUploads: list<string>,
     *     issuedAt: int,
     *     expiresAt: int,
     *     meta: array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        return [
            'v' => $this->v,
            'purpose' => $this->purpose,
            'formClass' => $this->formClass,
            'formId' => $this->formId,
            'version' => $this->version,
            'subjectType' => $this->subjectType,
            'subjectId' => $this->subjectId,
            'tenantId' => $this->tenantId,
            'ownerKey' => $this->ownerKey,
            'idempotencyKey' => $this->idempotencyKey,
            'optimisticLockHash' => $this->optimisticLockHash,
            'allowedProviders' => $this->allowedProviders,
            'allowedUploads' => $this->allowedUploads,
            'issuedAt' => $this->issuedAt,
            'expiresAt' => $this->expiresAt,
            'meta' => $this->meta,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if (($data['v'] ?? null) !== 1) {
            throw new InvalidContextTokenException('Unsupported form context token version.');
        }

        $purpose = self::requireString($data, 'purpose');
        $formClass = self::requireString($data, 'formClass');
        $formId = self::requireString($data, 'formId');
        $version = self::requireInt($data, 'version');
        $ownerKey = self::requireString($data, 'ownerKey');
        $idempotencyKey = self::requireString($data, 'idempotencyKey');
        $issuedAt = self::requireInt($data, 'issuedAt');
        $expiresAt = self::requireInt($data, 'expiresAt');

        $subjectType = self::optionalString($data, 'subjectType');
        $subjectId = self::optionalIntOrString($data, 'subjectId');
        $tenantId = self::optionalIntOrString($data, 'tenantId');
        $optimisticLockHash = self::optionalString($data, 'optimisticLockHash');

        $allowedProviders = [];
        $rawProviders = $data['allowedProviders'] ?? null;
        if (! is_array($rawProviders)) {
            throw new InvalidContextTokenException('Malformed allowedProviders claim in form context token.');
        }

        foreach ($rawProviders as $fieldPath => $providerClass) {
            if (! is_string($fieldPath) || ! is_string($providerClass) || ! class_exists($providerClass) || ! is_a($providerClass, OptionProviderContract::class, true)) {
                throw new InvalidContextTokenException('Invalid option provider claim in form context token.');
            }
            $allowedProviders[$fieldPath] = $providerClass;
        }

        $allowedUploads = [];
        $rawUploads = $data['allowedUploads'] ?? null;
        if (! is_array($rawUploads)) {
            throw new InvalidContextTokenException('Malformed allowedUploads claim in form context token.');
        }

        foreach ($rawUploads as $uploadField) {
            if (! is_string($uploadField)) {
                throw new InvalidContextTokenException('Invalid upload field claim in form context token.');
            }
            $allowedUploads[] = $uploadField;
        }

        $meta = [];
        $rawMeta = $data['meta'] ?? [];
        if (! is_array($rawMeta)) {
            throw new InvalidContextTokenException('Malformed meta claim in form context token.');
        }

        foreach ($rawMeta as $metaKey => $metaValue) {
            if (! is_string($metaKey)) {
                throw new InvalidContextTokenException('Invalid meta claim in form context token.');
            }
            $meta[$metaKey] = $metaValue;
        }

        return new self(
            v: 1,
            purpose: $purpose,
            formClass: $formClass,
            formId: $formId,
            version: $version,
            subjectType: $subjectType,
            subjectId: $subjectId,
            tenantId: $tenantId,
            ownerKey: $ownerKey,
            idempotencyKey: $idempotencyKey,
            optimisticLockHash: $optimisticLockHash,
            allowedProviders: $allowedProviders,
            allowedUploads: $allowedUploads,
            issuedAt: $issuedAt,
            expiresAt: $expiresAt,
            meta: $meta,
        );
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function requireString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new InvalidContextTokenException("Missing or invalid [{$key}] claim in form context token.");
        }

        return $value;
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function requireInt(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (! is_int($value)) {
            throw new InvalidContextTokenException("Missing or invalid [{$key}] claim in form context token.");
        }

        return $value;
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidContextTokenException("Invalid [{$key}] claim in form context token.");
        }

        return $value;
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private static function optionalIntOrString(array $data, string $key): int|string|null
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if (! is_int($value) && ! is_string($value)) {
            throw new InvalidContextTokenException("Invalid [{$key}] claim in form context token.");
        }

        return $value;
    }
}
