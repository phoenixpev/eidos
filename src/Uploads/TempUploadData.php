<?php

declare(strict_types=1);

namespace Eidos\Forms\Uploads;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Support\TenantContext;
use InvalidArgumentException;
use SensitiveParameter;

final readonly class TempUploadData
{
    public ?string $tenantId;

    public string $tokenHash;

    public string $formKey;

    public string $fieldPath;

    public string $ownerKeyHash;

    public TempUploadStatus $status;

    public string $transport;

    public ?string $uploadSessionId;

    public string $disk;

    public string $path;

    public string $originalName;

    public ?string $clientMime;

    public ?string $detectedMime;

    public ?string $extension;

    public int $size;

    public ?string $checksumSha256;

    public string $variant;

    public ?string $derivedFromId;

    public ?string $scanDriver;

    public ?string $scanStatus;

    /**
     * @var list<string>|null
     */
    public ?array $scanSignatures;

    public ?string $scanEngineVersion;

    public int $scanAttempts;

    public ?CarbonImmutable $scannedAt;

    public ?string $quarantineDisk;

    public ?string $quarantinePath;

    public ?CarbonImmutable $promotedAt;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $meta;

    public CarbonImmutable $expiresAt;

    /**
     * @param  list<string>|null  $scanSignatures
     * @param  array<string, mixed>|null  $meta
     */
    public function __construct(
        #[SensitiveParameter]
        string $token,
        string $formKey,
        string $fieldPath,
        #[SensitiveParameter]
        string $ownerKey,
        string $disk,
        string $path,
        #[SensitiveParameter]
        string $originalName,
        int $size,
        DateTimeInterface $expiresAt,
        int|string|null $tenantId = null,
        TempUploadStatus $status = TempUploadStatus::Uploaded,
        string $transport = 'multipart_form',
        ?string $uploadSessionId = null,
        ?string $clientMime = null,
        ?string $detectedMime = null,
        ?string $extension = null,
        ?string $checksumSha256 = null,
        string $variant = 'original',
        ?string $derivedFromId = null,
        ?string $scanDriver = null,
        ?string $scanStatus = null,
        ?array $scanSignatures = null,
        ?string $scanEngineVersion = null,
        int $scanAttempts = 0,
        ?DateTimeInterface $scannedAt = null,
        ?string $quarantineDisk = null,
        ?string $quarantinePath = null,
        ?DateTimeInterface $promotedAt = null,
        ?array $meta = null,
    ) {
        if (trim($token) === '') {
            throw new InvalidArgumentException('Temporary upload token must not be empty.');
        }

        if (trim($formKey) === '') {
            throw new InvalidArgumentException('Temporary upload form key must not be empty.');
        }

        if (trim($fieldPath) === '') {
            throw new InvalidArgumentException('Temporary upload field path must not be empty.');
        }

        if (trim($ownerKey) === '') {
            throw new InvalidArgumentException('Temporary upload owner key must not be empty.');
        }

        if (trim($disk) === '') {
            throw new InvalidArgumentException('Temporary upload disk must not be empty.');
        }

        if (trim($path) === '') {
            throw new InvalidArgumentException('Temporary upload path must not be empty.');
        }

        if (trim($transport) === '') {
            throw new InvalidArgumentException('Temporary upload transport must not be empty.');
        }

        if (trim($variant) === '') {
            throw new InvalidArgumentException('Temporary upload variant must not be empty.');
        }

        if ($size < 0) {
            throw new InvalidArgumentException('Temporary upload size must be non-negative.');
        }

        if ($scanAttempts < 0) {
            throw new InvalidArgumentException('Temporary upload scan attempts must be non-negative.');
        }

        $normalizedSignatures = null;
        if ($scanSignatures !== null) {
            $normalizedSignatures = [];
            foreach ($scanSignatures as $signature) {
                if (! is_string($signature)) {
                    throw new InvalidArgumentException('Scan signatures must be strings.');
                }

                $normalizedSignatures[] = $signature;
            }
        }

        $this->tenantId = TenantContext::normalize($tenantId);
        $this->tokenHash = hash('sha256', $token);
        $this->formKey = $formKey;
        $this->fieldPath = $fieldPath;
        $this->ownerKeyHash = hash('sha256', $ownerKey);
        $this->status = $status;
        $this->transport = $transport;
        $this->uploadSessionId = $uploadSessionId;
        $this->disk = $disk;
        $this->path = $path;
        $this->originalName = $originalName;
        $this->clientMime = $clientMime;
        $this->detectedMime = $detectedMime;
        $this->extension = $extension;
        $this->size = $size;
        $this->checksumSha256 = $checksumSha256;
        $this->variant = $variant;
        $this->derivedFromId = $derivedFromId;
        $this->scanDriver = $scanDriver;
        $this->scanStatus = $scanStatus;
        $this->scanSignatures = $normalizedSignatures;
        $this->scanEngineVersion = $scanEngineVersion;
        $this->scanAttempts = $scanAttempts;
        $this->scannedAt = $scannedAt !== null ? CarbonImmutable::instance($scannedAt)->utc() : null;
        $this->quarantineDisk = $quarantineDisk;
        $this->quarantinePath = $quarantinePath;
        $this->promotedAt = $promotedAt !== null ? CarbonImmutable::instance($promotedAt)->utc() : null;
        $this->meta = $meta;
        $this->expiresAt = CarbonImmutable::instance($expiresAt)->utc();
    }
}
