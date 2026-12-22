<?php

declare(strict_types=1);

namespace Eidos\Forms\Uploads;

use Eidos\Forms\Support\TenantContext;
use InvalidArgumentException;
use SensitiveParameter;

final readonly class BeginUploadRequest
{
    public ?string $tenantId;

    public string $ownerKeyHash;

    public string $contextIdempotencyHash;

    public ?string $clientSha256;

    /** @var list<string> */
    public array $acceptedTypes;

    /**
     * @param  list<string>  $acceptedTypes
     */
    public function __construct(
        public string $formKey,
        public string $fieldPath,
        #[SensitiveParameter]
        string $ownerKey,
        #[SensitiveParameter]
        string $contextIdempotencyKey,
        public int $uploadLength,
        #[SensitiveParameter]
        public string $filename = 'upload',
        public ?string $mime = null,
        int|string|null $tenantId = null,
        public ?string $checksumAlgorithm = null,
        ?string $clientSha256 = null,
        public ?int $chunkSizeBytes = null,
        public ?int $maxFileSizeBytes = null,
        array $acceptedTypes = [],
        public ?int $lastModified = null,
        public int $ttlHours = 24,
    ) {
        if (trim($this->formKey) === '') {
            throw new InvalidArgumentException('Upload session form key cannot be empty.');
        }

        if (trim($this->fieldPath) === '') {
            throw new InvalidArgumentException('Upload session field path cannot be empty.');
        }

        if (trim($ownerKey) === '') {
            throw new InvalidArgumentException('Upload session owner key cannot be empty.');
        }

        if (trim($contextIdempotencyKey) === '') {
            throw new InvalidArgumentException('Upload session context idempotency key cannot be empty.');
        }

        if ($this->uploadLength < 0) {
            throw new InvalidArgumentException('Upload length must be non-negative.');
        }

        if ($this->ttlHours < 1) {
            throw new InvalidArgumentException('Upload session TTL hours must be at least 1.');
        }

        $normalizedSha = $clientSha256 !== null ? strtolower(trim($clientSha256)) : null;
        if ($normalizedSha !== null && $normalizedSha !== '' && preg_match('/^[0-9a-f]{64}$/', $normalizedSha) !== 1) {
            throw new InvalidArgumentException('Client SHA-256 digest must be a 64-character hexadecimal string.');
        }

        $this->tenantId = TenantContext::normalize($tenantId);
        $this->ownerKeyHash = hash('sha256', $ownerKey);
        $this->contextIdempotencyHash = hash('sha256', $contextIdempotencyKey);
        $this->clientSha256 = $normalizedSha !== '' ? $normalizedSha : null;
        $this->acceptedTypes = array_values($acceptedTypes);
    }
}
