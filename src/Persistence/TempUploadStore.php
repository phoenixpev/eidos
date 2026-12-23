<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\TempFileUploaded;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Exceptions\UploadScanBlockedException;
use Eidos\Forms\Forms\Config\FileScanningConfig;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Scanning\FileScannerManager;
use Eidos\Forms\Scanning\ScanCoordinator;
use Eidos\Forms\Support\ImageProcessor;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Uploads\TempUploadData;
use Eidos\Forms\Uploads\UploadOwner;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use SensitiveParameter;

final class TempUploadStore
{
    private const BLOCKED_EXTENSIONS = [
        'php',
        'php1',
        'php2',
        'php3',
        'php4',
        'php5',
        'php7',
        'php8',
        'pht',
        'phtml',
        'phps',
        'phar',
        'inc',
        'exe',
        'dll',
        'msi',
        'bat',
        'cmd',
        'ps1',
        'vbs',
        'sh',
        'js',
        'mjs',
        'cjs',
        'html',
        'htm',
        'xhtml',
        'shtml',
        'xml',
        'svg',
        'svgz',
        'htaccess',
        'htpasswd',
        'user.ini',
        'asp',
        'aspx',
        'jsp',
        'cgi',
        'pl',
        'py',
    ];

    private const TOKEN_PATTERN = '/^tmp_([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i';

    private const TENANT_SEGMENT_PATTERN = '/^t_[0-9a-f]{24}$/';

    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Validate and store an uploaded file as a temporary upload with a JSON sidecar.
     *
     * @param  list<string>|null  $acceptedTypes
     * @param  array{width?: int, height?: int}|null  $minDimensions
     * @param  array<string, mixed>|null  $scanOverrides
     * @return array{
     *     token: string,
     *     name: string,
     *     originalName: string,
     *     size: int,
     *     mime: string,
     *     width: int|null,
     *     height: int|null,
     *     disk: string,
     *     storedPath: string,
     *     fieldPath: string,
     *     formId: string,
     *     ownerKey: string,
     *     createdAt: string,
     *     previewUrl: string|null,
     *     checksumSha256: string|null,
     *     status: string,
     *     scan: array{status: string, message?: string}
     * }
     */
    public function store(
        UploadedFile $file,
        string $ownerKey,
        string $formId,
        string $fieldPath,
        ?array $acceptedTypes = null,
        ?int $maxSizeKb = null,
        ?array $minDimensions = null,
        ?string $disk = null,
        ?string $directory = null,
        int|string|null $tenantId = null,
        ?float $aspectRatio = null,
        ?float $aspectRatioTolerance = null,
        ?int $resizeMaxWidth = null,
        ?int $resizeMaxHeight = null,
        bool $convertToWebp = false,
        int $webpQuality = 85,
        bool $stripExif = false,
        ?FileScanningConfig $scanConfig = null,
        ?array $scanOverrides = null,
    ): array {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'file' => ['The uploaded file is invalid or failed to upload.'],
            ]);
        }

        $originalName = $this->sanitizeOriginalName($file->getClientOriginalName());
        $clientExtension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $guessedExtension = strtolower((string) ($file->guessExtension() ?? ''));

        $this->assertSafeExtension($originalName, $clientExtension, $guessedExtension);

        $mime = $this->detectMimeType($file);
        if ($acceptedTypes !== null && $acceptedTypes !== [] && ! $this->matchesAcceptedTypes($mime, $clientExtension, $guessedExtension, $acceptedTypes)) {
            throw ValidationException::withMessages([
                'file' => ['The uploaded file type is not allowed for this field.'],
            ]);
        }

        $effectiveMaxSizeKb = $maxSizeKb ?? $this->defaultMaxSizeKb();
        $size = (int) ($file->getSize() ?: 0);
        if ($effectiveMaxSizeKb > 0 && $size > ($effectiveMaxSizeKb * 1024)) {
            throw ValidationException::withMessages([
                'file' => ["The uploaded file must not exceed {$effectiveMaxSizeKb} KB."],
            ]);
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
            throw ValidationException::withMessages([
                'file' => ['Unable to read the uploaded file.'],
            ]);
        }

        $storageExt = $this->resolveSafeStorageExtension($guessedExtension, $clientExtension);
        $processedPath = null;

        if ($minDimensions !== null || $aspectRatio !== null) {
            $minWidth = $minDimensions !== null && isset($minDimensions['width']) && $minDimensions['width'] > 0
                ? (int) $minDimensions['width']
                : null;
            $minHeight = $minDimensions !== null && isset($minDimensions['height']) && $minDimensions['height'] > 0
                ? (int) $minDimensions['height']
                : null;
            $effectiveTolerance = $aspectRatioTolerance ?? $this->defaultAspectRatioTolerance();

            $validated = $this->imageProcessor()->validateDimensions(
                filePath: $realPath,
                minWidth: $minWidth,
                minHeight: $minHeight,
                aspectRatio: $aspectRatio,
                tolerance: $effectiveTolerance,
            );
            $width = $validated['width'];
            $height = $validated['height'];
        } else {
            [$width, $height] = $this->extractImageDimensions($file, $mime);
        }

        $shouldProcess = str_starts_with($mime, 'image/')
            && $mime !== 'image/svg+xml'
            && ($resizeMaxWidth !== null || $resizeMaxHeight !== null || $convertToWebp || $stripExif);

        try {
            if ($shouldProcess) {
                $processed = $this->imageProcessor()->process(
                    sourcePath: $realPath,
                    maxWidth: $resizeMaxWidth,
                    maxHeight: $resizeMaxHeight,
                    convertToWebp: $convertToWebp,
                    webpQuality: $webpQuality,
                    stripExif: $stripExif,
                );

                if ($processed['transformed']) {
                    $processedPath = $processed['path'];
                    $width = $processed['width'];
                    $height = $processed['height'];
                    $mime = $processed['mime'];
                    $size = $processed['size'];
                    $storageExt = $this->resolveSafeStorageExtension($processed['extension'], $storageExt);
                }
            }

            $normalizedTenantId = TenantContext::normalize($tenantId);
            $tenantSegment = TenantContext::pathSegment($normalizedTenantId);

            $tempDisk = $disk !== null && $disk !== '' ? $disk : $this->defaultTempDisk();
            $baseTempDir = $this->normalizeDirectory($directory !== null && $directory !== '' ? $directory : $this->defaultTempDirectory());
            $tempDir = $tenantSegment !== null ? $this->normalizePath($baseTempDir.'/'.$tenantSegment) : $baseTempDir;

            $uuid = Str::uuid()->toString();
            $token = 'tmp_'.$uuid;
            $storedPath = $this->normalizePath($tempDir.'/'.$uuid.($storageExt !== '' ? '.'.$storageExt : ''));
            $metaPath = $this->normalizePath($tempDir.'/'.$uuid.'.meta.json');

            $storage = Storage::disk($tempDisk);
            $readPath = $processedPath ?? $realPath;
            $checksumSha256 = $this->computeSha256($readPath);

            $stream = fopen($readPath, 'rb');
            if ($stream === false) {
                throw ValidationException::withMessages([
                    'file' => ['Unable to open the uploaded file for storage.'],
                ]);
            }

            try {
                $stored = $storage->writeStream($storedPath, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } finally {
            if ($processedPath !== null && is_file($processedPath)) {
                @unlink($processedPath);
            }
        }

        if (! $stored) {
            throw new \RuntimeException('Failed to persist temporary uploaded file.');
        }

        $createdAt = CarbonImmutable::now('UTC')->format(DATE_ATOM);

        $metadata = [
            'token' => $token,
            'disk' => $tempDisk,
            'ownerKey' => $ownerKey,
            'tenantId' => $normalizedTenantId,
            'formId' => $formId,
            'fieldPath' => $fieldPath,
            'originalName' => $originalName,
            'mime' => $mime,
            'size' => $size,
            'width' => $width,
            'height' => $height,
            'storedPath' => $storedPath,
            'checksumSha256' => $checksumSha256,
            'createdAt' => $createdAt,
        ];

        try {
            $metaWritten = $storage->put($metaPath, json_encode($metadata, JSON_THROW_ON_ERROR));
        } catch (\Throwable $exception) {
            self::safeDelete($storage, $storedPath, $tempDisk, $formId);

            throw $exception;
        }

        if (! $metaWritten) {
            self::safeDelete($storage, $storedPath, $tempDisk, $formId);

            throw new \RuntimeException('Failed to persist temporary upload metadata.');
        }

        $scanCoordinator = $this->getScanCoordinator();
        $scanSettings = $scanCoordinator?->resolveSettings($scanConfig, $scanOverrides);
        $scanningEnabled = $scanSettings !== null
            ? $scanSettings['enabled']
            : $this->defaultScanningEnabled($scanConfig, $scanOverrides);
        $requireClean = $scanSettings !== null ? $scanSettings['require_clean'] : $this->defaultRequireClean($scanConfig, $scanOverrides);

        $ledger = $this->getLedger();
        $ledgerUnavailable = $ledger === null || ! $ledger->isAvailable();
        $status = TempUploadStatus::Uploaded->value;
        /** @var array{status: string, message?: string} $scanState */
        $scanState = ['status' => ScanStatus::Skipped->value];
        $previewUrl = $scanningEnabled ? null : $this->buildPreviewUrl($formId, $token, $tenantSegment);

        if ($scanningEnabled && ($ledgerUnavailable || $scanCoordinator === null)) {
            $reason = $ledgerUnavailable ? 'ledger_unavailable' : 'scanner_coordinator_unavailable';
            self::logWarning(
                $ledgerUnavailable
                    ? 'File scanning is enabled but the form_temp_uploads ledger table is not migrated.'
                    : 'File scanning is enabled but the scan coordinator is unavailable.',
                [
                    'form_id' => $formId,
                    'form_key' => $formId,
                    'tenant_id' => $normalizedTenantId,
                    'field_path' => $fieldPath,
                    'reason' => $reason,
                ],
            );

            $scanState = [
                'status' => ScanStatus::Error->value,
                'message' => $this->translatedUploadMessage(
                    'form-builder::form-builder.upload.scan_failed',
                    'This file could not be checked for viruses. Please retry the check or upload again.',
                ),
            ];
            $previewUrl = null;

            if ($requireClean) {
                self::safeDelete($storage, $storedPath, $tempDisk, $formId);
                self::safeDelete($storage, $metaPath, $tempDisk, $formId);

                return [
                    'token' => $token,
                    'name' => $originalName,
                    'originalName' => $originalName,
                    'size' => $size,
                    'mime' => $mime,
                    'width' => $width,
                    'height' => $height,
                    'disk' => $tempDisk,
                    'storedPath' => $storedPath,
                    'fieldPath' => $fieldPath,
                    'formId' => $formId,
                    'ownerKey' => $ownerKey,
                    'createdAt' => $createdAt,
                    'previewUrl' => null,
                    'checksumSha256' => $checksumSha256,
                    'status' => TempUploadStatus::ScanFailed->value,
                    'scan' => $scanState,
                ];
            }
        }

        if ($ledger !== null && ! $ledgerUnavailable) {
            $clientMime = $this->detectClientMime($file);
            $metaPayload = ($width !== null || $height !== null)
                ? ['width' => $width, 'height' => $height]
                : null;

            $data = new TempUploadData(
                token: $token,
                formKey: $formId,
                fieldPath: $fieldPath,
                ownerKey: $ownerKey,
                disk: $tempDisk,
                path: $storedPath,
                originalName: $originalName,
                size: $size,
                expiresAt: CarbonImmutable::now('UTC')->addHours($this->defaultPruneAfterHours()),
                tenantId: $normalizedTenantId,
                status: TempUploadStatus::Uploaded,
                transport: 'multipart_form',
                clientMime: $clientMime,
                detectedMime: $this->truncateString($mime, 255),
                extension: $storageExt !== '' ? $this->truncateString($storageExt, 16) : null,
                checksumSha256: $checksumSha256,
                scanStatus: $scanningEnabled ? 'pending' : ScanStatus::Skipped->value,
                meta: $metaPayload,
            );

            try {
                // TempUploadLedger::create() already dispatches TempUploadReceived.
                $record = $ledger->create($data);
            } catch (\Throwable $exception) {
                self::safeDelete($storage, $storedPath, $tempDisk, $formId);
                self::safeDelete($storage, $metaPath, $tempDisk, $formId);

                throw $exception;
            }

            if ($scanningEnabled && $scanCoordinator !== null) {
                $record = $scanCoordinator->handleUploaded($record, $scanConfig, $scanOverrides);
                $status = $record->status->value;
                $scanState = $this->formatScanState($record);
                $previewUrl = $this->canIssuePreview($record, $requireClean)
                    ? $this->buildPreviewUrl($formId, $token, $tenantSegment)
                    : null;
            } elseif ($scanningEnabled) {
                $status = $record->status->value;
            }
        }

        $eventTenantId = $normalizedTenantId !== null
            ? (is_int($tenantId) ? $tenantId : $normalizedTenantId)
            : null;

        $this->dispatchEvent(new TempFileUploaded(
            formId: $formId,
            fieldPath: $fieldPath,
            token: $token,
            ownerKey: $ownerKey,
            mime: $mime,
            size: $size,
            disk: $tempDisk,
            path: $storedPath,
            tenantId: $eventTenantId,
        ));

        return [
            'token' => $token,
            'name' => $originalName,
            'originalName' => $originalName,
            'size' => $size,
            'mime' => $mime,
            'width' => $width,
            'height' => $height,
            'disk' => $tempDisk,
            'storedPath' => $storedPath,
            'fieldPath' => $fieldPath,
            'formId' => $formId,
            'ownerKey' => $ownerKey,
            'createdAt' => $createdAt,
            'previewUrl' => $previewUrl,
            'checksumSha256' => $checksumSha256,
            'status' => $status,
            'scan' => $scanState,
        ];
    }

    /**
     * Load temporary upload metadata scoped to `ownerKey`, `formId`, and `tenantId`.
     *
     * @return array<string, mixed>
     */
    public function find(string $token, string $ownerKey, string $formId, int|string|null $tenantId = null): array
    {
        $normalizedTenantId = TenantContext::normalize($tenantId);
        $metadata = $this->readVerifiedMetadata($token, $normalizedTenantId);

        if (
            ! is_string($metadata['formId'] ?? null)
            || ! hash_equals($metadata['formId'], $formId)
            || ! $this->tenantMatches($metadata['tenantId'] ?? null, $normalizedTenantId)
        ) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        if (is_string($metadata['ownerKey'] ?? null)) {
            if (! hash_equals($metadata['ownerKey'], $ownerKey)) {
                throw new InvalidUploadTokenException('The requested upload could not be found.');
            }

            return $metadata;
        }

        // Async FinalizeResumableUploadJob and AnnotationRenderer write sidecar metadata without
        // raw ownerKey because raw ownerKey is never persisted on upload session/ledger rows.
        // Verify ownership strictly against form_temp_uploads.owner_key_hash (failing closed if absent).
        if (array_key_exists('ownerKey', $metadata) && $metadata['ownerKey'] !== null) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        $ledgerRecord = $this->findRecordForStatus($token, $ownerKey, $formId, $normalizedTenantId);
        if (! $ledgerRecord instanceof TempUpload) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        $metadata['ownerKey'] = $ownerKey;

        return $metadata;
    }

    /**
     * Load temporary upload metadata for signed preview responses (`signed` middleware verifies URL).
     *
     * @return array<string, mixed>
     */
    public function findForPreview(
        string $token,
        string $formId,
        int|string|null $tenantId = null,
        ?string $tenantSegment = null,
        bool $allowStatelessSegment = false,
    ): array {
        $normalizedTenantId = TenantContext::normalize($tenantId);

        if ($normalizedTenantId === null && $tenantSegment !== null && $tenantSegment !== '' && $allowStatelessSegment) {
            $metadata = $this->readVerifiedMetadata($token, null, $tenantSegment);
            $metaTenantId = $metadata['tenantId'] ?? null;
            $expectedMetaSegment = is_int($metaTenantId) || is_string($metaTenantId)
                ? TenantContext::pathSegment($metaTenantId)
                : null;

            if (
                ! is_string($metadata['formId'] ?? null)
                || ! hash_equals($metadata['formId'], $formId)
                || $expectedMetaSegment === null
                || ! hash_equals($expectedMetaSegment, $tenantSegment)
            ) {
                throw new InvalidUploadTokenException('The requested upload could not be found.');
            }

            return $metadata;
        }

        if ($tenantSegment !== null && $tenantSegment !== '') {
            $expectedSegment = TenantContext::pathSegment($normalizedTenantId);
            if ($expectedSegment === null || ! hash_equals($expectedSegment, $tenantSegment)) {
                throw new InvalidUploadTokenException('The requested upload could not be found.');
            }
        }

        $metadata = $this->readVerifiedMetadata($token, $normalizedTenantId, $tenantSegment);

        if (
            ! is_string($metadata['formId'] ?? null)
            || ! hash_equals($metadata['formId'], $formId)
            || ! $this->tenantMatches($metadata['tenantId'] ?? null, $normalizedTenantId)
        ) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        return $metadata;
    }

    public function delete(string $token, string $ownerKey, string $formId, int|string|null $tenantId = null): bool
    {
        try {
            $uuid = $this->extractUuid($token);
            $metadata = $this->find($token, $ownerKey, $formId, $tenantId);
        } catch (InvalidUploadTokenException) {
            return false;
        }

        $disk = $this->resolveDiskFromMeta($metadata);
        $storedPath = is_string($metadata['storedPath'] ?? null) ? $this->normalizePath($metadata['storedPath']) : '';
        $metaPath = $this->metaPathForUuid($uuid, $storedPath);

        $storage = Storage::disk($disk);
        if ($storedPath !== '') {
            self::safeDelete($storage, $storedPath, $disk, $formId);
        }

        $deleted = self::safeDelete($storage, $metaPath, $disk, $formId);

        $fieldPath = is_string($metadata['fieldPath'] ?? null) ? $metadata['fieldPath'] : '';
        if ($fieldPath !== '') {
            $record = $this->findRecord($token, $ownerKey, $formId, $fieldPath, $tenantId);
            $ledger = $this->getLedger();
            if (
                $record instanceof TempUpload
                && $ledger !== null
                && $record->status !== TempUploadStatus::Quarantined
                && $record->status->canTransitionTo(TempUploadStatus::Deleted)
            ) {
                try {
                    $ledger->transition($record, TempUploadStatus::Deleted);
                } catch (\Throwable) {
                    // Concurrent transition or deletion must not mask file removal.
                }
            }
        }

        return $deleted;
    }

    /**
     * Resolve the temp upload ledger repository when database bindings are available.
     */
    public function getLedger(): ?TempUploadRepositoryContract
    {
        if ($this->container->bound(TempUploadRepositoryContract::class)) {
            return $this->container->make(TempUploadRepositoryContract::class);
        }

        if ($this->container->bound(TempUploadLedger::class)) {
            return $this->container->make(TempUploadLedger::class);
        }

        if ($this->container->bound('db')) {
            return new TempUploadLedger($this->container);
        }

        return null;
    }

    /**
     * Resolve the scan coordinator when scanner and ledger bindings are available.
     */
    public function getScanCoordinator(): ?ScanCoordinator
    {
        if ($this->container->bound(ScanCoordinator::class)) {
            return $this->container->make(ScanCoordinator::class);
        }

        $ledger = $this->getLedger();
        if ($ledger === null) {
            return null;
        }

        $scanners = $this->container->bound(FileScannerManager::class)
            ? $this->container->make(FileScannerManager::class)
            : null;

        if (! $scanners instanceof FileScannerManager) {
            return null;
        }

        return new ScanCoordinator($scanners, $ledger, $this->container);
    }

    public function isLedgerAvailable(): bool
    {
        $ledger = $this->getLedger();

        return $ledger !== null && $ledger->isAvailable();
    }

    /**
     * Look up a temporary upload ledger row strictly scoped by token, owner, form, field, and tenant.
     */
    public function findRecord(
        #[SensitiveParameter]
        string $token,
        #[SensitiveParameter]
        string $ownerKey,
        string $formId,
        string $fieldPath,
        int|string|null $tenantId = null,
    ): ?TempUpload {
        $ledger = $this->getLedger();
        if ($ledger === null || ! $ledger->isAvailable()) {
            return null;
        }

        try {
            $this->extractUuid($token);
            $owner = UploadOwner::make(
                formKey: $formId,
                fieldPath: $fieldPath,
                ownerKey: $ownerKey,
                tenantId: $tenantId,
            );
        } catch (\Throwable) {
            return null;
        }

        $record = $ledger->findByToken($token, $owner);
        if (! $record instanceof TempUpload || $record->expires_at->isPast()) {
            return null;
        }

        return $record;
    }

    /**
     * Look up a temporary upload ledger row for status/rescan endpoints (strictly tenant, form, and owner scoped).
     */
    public function findRecordForStatus(
        #[SensitiveParameter]
        string $token,
        #[SensitiveParameter]
        string $ownerKey,
        string $formId,
        int|string|null $tenantId = null,
    ): ?TempUpload {
        $ledger = $this->getLedger();
        if ($ledger === null || ! $ledger->isAvailable()) {
            return null;
        }

        try {
            $this->extractUuid($token);
            $normalizedTenantId = TenantContext::normalize($tenantId);
        } catch (\Throwable) {
            return null;
        }

        $tokenHash = hash('sha256', $token);
        $ownerKeyHash = hash('sha256', $ownerKey);
        $query = $this->newTempUploadModel($ledger)->newQuery()
            ->where('token_hash', $tokenHash)
            ->where('form_key', $formId)
            ->where('owner_key_hash', $ownerKeyHash);

        if ($normalizedTenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenantId);
        }

        $record = $query->first();
        if (! $record instanceof TempUpload) {
            return null;
        }

        $tenantMatches = $normalizedTenantId === null
            ? $record->tenant_id === null
            : ($record->tenant_id !== null && hash_equals($normalizedTenantId, $record->tenant_id));

        if (
            ! $tenantMatches
            || ! hash_equals($tokenHash, $record->token_hash)
            || ! hash_equals($ownerKeyHash, $record->owner_key_hash)
            || ! hash_equals($formId, $record->form_key)
            || $record->expires_at->isPast()
        ) {
            return null;
        }

        return $record;
    }

    /**
     * Look up a temporary upload ledger row for signed preview enforcement.
     */
    public function findRecordForPreview(
        #[SensitiveParameter]
        string $token,
        string $formId,
        int|string|null $tenantId = null,
        ?string $tenantSegment = null,
        bool $allowStatelessSegment = false,
    ): ?TempUpload {
        $ledger = $this->getLedger();
        if ($ledger === null || ! $ledger->isAvailable()) {
            return null;
        }

        try {
            $this->extractUuid($token);
            $normalizedTenantId = TenantContext::normalize($tenantId);
        } catch (\Throwable) {
            return null;
        }

        $tokenHash = hash('sha256', $token);

        if ($normalizedTenantId === null && $tenantSegment !== null && $tenantSegment !== '' && $allowStatelessSegment) {
            if (preg_match(self::TENANT_SEGMENT_PATTERN, $tenantSegment) !== 1) {
                return null;
            }

            $record = $this->newTempUploadModel($ledger)->newQuery()
                ->where('token_hash', $tokenHash)
                ->where('form_key', $formId)
                ->first();

            if (! $record instanceof TempUpload || $record->tenant_id === null || $record->expires_at->isPast()) {
                return null;
            }

            $expectedSegment = TenantContext::pathSegment($record->tenant_id);
            if ($expectedSegment === null || ! hash_equals($expectedSegment, $tenantSegment)) {
                return null;
            }

            return hash_equals($tokenHash, $record->token_hash) && hash_equals($formId, $record->form_key)
                ? $record
                : null;
        }

        if ($tenantSegment !== null && $tenantSegment !== '') {
            if (preg_match(self::TENANT_SEGMENT_PATTERN, $tenantSegment) !== 1) {
                return null;
            }

            $expectedSegment = TenantContext::pathSegment($normalizedTenantId);
            if ($expectedSegment === null || ! hash_equals($expectedSegment, $tenantSegment)) {
                return null;
            }
        }

        $query = $this->newTempUploadModel($ledger)->newQuery()
            ->where('token_hash', $tokenHash)
            ->where('form_key', $formId);

        if ($normalizedTenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenantId);
        }

        $record = $query->first();
        if (! $record instanceof TempUpload) {
            return null;
        }

        $tenantMatches = $normalizedTenantId === null
            ? $record->tenant_id === null
            : ($record->tenant_id !== null && hash_equals($normalizedTenantId, $record->tenant_id));

        if (
            ! $tenantMatches
            || ! hash_equals($tokenHash, $record->token_hash)
            || ! hash_equals($formId, $record->form_key)
            || $record->expires_at->isPast()
        ) {
            return null;
        }

        return $record;
    }

    /**
     * Reload a temporary upload ledger row strictly scoped by ID and tenant.
     */
    public function findRecordById(string $uploadId, int|string|null $tenantId): ?TempUpload
    {
        $ledger = $this->getLedger();
        if ($uploadId === '' || $ledger === null || ! $ledger->isAvailable()) {
            return null;
        }

        $normalizedTenantId = TenantContext::normalize($tenantId);
        $query = $this->newTempUploadModel($ledger)->newQuery()->where('id', $uploadId);

        if ($normalizedTenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenantId);
        }

        $record = $query->first();

        return $record instanceof TempUpload ? $record : null;
    }

    /**
     * Generate a temporary signed preview URL for an upload token.
     */
    public function previewUrlFor(string $formId, string $token, int|string|null $tenantId = null): ?string
    {
        $normalizedTenantId = TenantContext::normalize($tenantId);
        $tenantSegment = TenantContext::pathSegment($normalizedTenantId);

        return $this->buildPreviewUrl($formId, $token, $tenantSegment);
    }

    /**
     * Map a ledger upload record into the additive HTTP `scan` payload shape.
     *
     * @return array{status: string, message?: string}
     */
    public function formatScanState(TempUpload $record): array
    {
        return match ($record->status) {
            TempUploadStatus::Clean => [
                'status' => in_array($record->scan_status, [
                    ScanStatus::Clean->value,
                    ScanStatus::Unscannable->value,
                    ScanStatus::Error->value,
                    ScanStatus::Skipped->value,
                ], true)
                    ? $record->scan_status
                    : ScanStatus::Clean->value,
            ],
            TempUploadStatus::Scanning, TempUploadStatus::Processing => [
                'status' => 'pending',
            ],
            TempUploadStatus::Uploaded => [
                'status' => $record->scan_status === ScanStatus::Skipped->value
                    ? ScanStatus::Skipped->value
                    : 'pending',
            ],
            TempUploadStatus::Infected => [
                'status' => ScanStatus::Infected->value,
                'message' => $this->translatedUploadMessage(
                    'form-builder::form-builder.upload.infected',
                    'This file was blocked because a threat was detected.',
                ),
            ],
            TempUploadStatus::Quarantined => $record->scan_status === ScanStatus::Unscannable->value
                ? [
                    'status' => ScanStatus::Unscannable->value,
                    'message' => $this->translatedUploadMessage(
                        'form-builder::form-builder.upload.unscannable',
                        'This file cannot be checked for viruses. Please upload a different file.',
                    ),
                ]
                : [
                    'status' => ScanStatus::Infected->value,
                    'message' => $this->translatedUploadMessage(
                        'form-builder::form-builder.upload.infected',
                        'This file was blocked because a threat was detected.',
                    ),
                ],
            TempUploadStatus::ScanFailed => $record->scan_status === ScanStatus::Infected->value
                ? [
                    'status' => ScanStatus::Infected->value,
                    'message' => $this->translatedUploadMessage(
                        'form-builder::form-builder.upload.infected',
                        'This file was blocked because a threat was detected.',
                    ),
                ]
                : [
                    'status' => ScanStatus::Error->value,
                    'message' => $this->translatedUploadMessage(
                        'form-builder::form-builder.upload.scan_failed',
                        'This file could not be checked for viruses. Please retry the check or upload again.',
                    ),
                ],
            TempUploadStatus::Rejected => $record->scan_status === ScanStatus::Unscannable->value
                ? [
                    'status' => ScanStatus::Unscannable->value,
                    'message' => $this->translatedUploadMessage(
                        'form-builder::form-builder.upload.unscannable',
                        'This file cannot be checked for viruses. Please upload a different file.',
                    ),
                ]
                : [
                    'status' => ScanStatus::Error->value,
                    'message' => $this->translatedUploadMessage(
                        'form-builder::form-builder.upload.rejected',
                        'This file was rejected and cannot be uploaded. Please choose a different file.',
                    ),
                ],
            TempUploadStatus::Promoted => [
                'status' => $record->scan_status ?? ScanStatus::Clean->value,
            ],
            TempUploadStatus::Expired => [
                'status' => ScanStatus::Error->value,
                'message' => $this->translatedUploadMessage(
                    'form-builder::form-builder.upload.expired',
                    'This file expired. Please upload it again.',
                ),
            ],
            TempUploadStatus::Deleted => [
                'status' => ScanStatus::Error->value,
                'message' => $this->translatedUploadMessage(
                    'form-builder::form-builder.upload.invalid',
                    'This upload could not be found. Please upload it again.',
                ),
            ],
        };
    }

    public function canIssuePreview(TempUpload $record, bool $requireClean = true): bool
    {
        if ($record->status === TempUploadStatus::Clean) {
            return true;
        }

        return ! $requireClean
            && $record->status === TempUploadStatus::Uploaded
            && $record->scan_status === ScanStatus::Skipped->value;
    }

    /**
     * Resolve effective scanning enabled/require_clean flags from global config, form config, and field overrides.
     *
     * @param  array<string, mixed>|null  $scanOverrides
     * @return array{enabled: bool, require_clean: bool}
     */
    public function resolveEffectiveScanFlags(?FileScanningConfig $scanConfig = null, ?array $scanOverrides = null): array
    {
        $coordinator = $this->getScanCoordinator();
        if ($coordinator !== null) {
            $settings = $coordinator->resolveSettings($scanConfig, $scanOverrides);

            return [
                'enabled' => $settings['enabled'],
                'require_clean' => $settings['require_clean'],
            ];
        }

        return [
            'enabled' => $this->defaultScanningEnabled($scanConfig, $scanOverrides),
            'require_clean' => $this->defaultRequireClean($scanConfig, $scanOverrides),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $scanOverrides
     */
    public function promote(
        string $token,
        string $ownerKey,
        string $formId,
        string $fieldPath,
        ?string $disk,
        ?string $directory,
        FormTransactionManager $transactions,
        int|string|null $tenantId = null,
        ?FileScanningConfig $scanConfig = null,
        ?array $scanOverrides = null,
    ): string {
        $uuid = $this->extractUuid($token);
        $metadata = $this->find($token, $ownerKey, $formId, $tenantId);

        if (! is_string($metadata['fieldPath'] ?? null) || ! hash_equals($metadata['fieldPath'], $fieldPath)) {
            throw new InvalidUploadTokenException('The upload token does not match the target field.');
        }

        $scanFlags = $this->resolveEffectiveScanFlags($scanConfig, $scanOverrides);
        $scanningEnabled = $scanFlags['enabled'];
        $requireClean = $scanFlags['require_clean'];

        $ledger = $this->getLedger();
        $ledgerAvailable = $ledger !== null && $ledger->isAvailable();

        if ($scanningEnabled && $requireClean && ! $ledgerAvailable) {
            throw UploadScanBlockedException::failed($fieldPath, null, 'ledger_unavailable');
        }

        $ledgerRecord = null;
        if ($ledger !== null && $ledgerAvailable) {
            $ledgerRecord = $this->findRecord($token, $ownerKey, $formId, $fieldPath, $tenantId);
            $scanCoordinator = $this->getScanCoordinator();

            if ($scanningEnabled && $requireClean && $scanCoordinator === null) {
                throw UploadScanBlockedException::failed($fieldPath, $ledgerRecord?->id, 'scanner_coordinator_unavailable');
            }

            if ($ledgerRecord === null && $scanningEnabled) {
                throw new InvalidUploadTokenException('The requested upload could not be found.');
            }

            if ($ledgerRecord !== null && $scanCoordinator !== null) {
                $mustGate = $scanningEnabled
                    || ! in_array($ledgerRecord->status, [TempUploadStatus::Uploaded, TempUploadStatus::Clean], true)
                    || ($ledgerRecord->status === TempUploadStatus::Uploaded && $ledgerRecord->scan_status === 'pending');

                if ($mustGate) {
                    $effectiveOverrides = (! $scanningEnabled && $ledgerRecord->status === TempUploadStatus::Uploaded && $ledgerRecord->scan_status === 'pending')
                        ? [...($scanOverrides ?? []), 'enabled' => true]
                        : $scanOverrides;
                    $ledgerRecord = $scanCoordinator->assertPromotable(
                        $ledgerRecord,
                        $fieldPath,
                        config: $scanConfig,
                        overrides: $effectiveOverrides,
                    );
                }
            }
        }

        $tempDisk = $this->resolveDiskFromMeta($metadata);
        $storedPath = is_string($metadata['storedPath'] ?? null) ? $this->normalizePath($metadata['storedPath']) : '';
        $metaPath = $this->metaPathForUuid($uuid, $storedPath);

        $tempStorage = Storage::disk($tempDisk);
        if ($storedPath === '' || ! $tempStorage->exists($storedPath)) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        $targetDisk = $disk !== null && $disk !== '' ? $disk : $this->defaultPermanentDisk();
        $targetDir = $this->normalizeDirectory($directory !== null && $directory !== '' ? $directory : 'uploads', 'uploads');
        $tenantSegment = TenantContext::pathSegment($tenantId);
        if ($tenantSegment !== null && ! in_array($tenantSegment, explode('/', $targetDir), true)) {
            $targetDir = $this->normalizePath($targetDir.'/'.$tenantSegment);
        }

        $rawExtension = strtolower(pathinfo($storedPath, PATHINFO_EXTENSION));
        $safeExtension = $this->isSafeStorageExtension($rawExtension) ? $rawExtension : '';
        $targetPath = $this->normalizePath($targetDir.'/'.Str::uuid()->toString().($safeExtension !== '' ? '.'.$safeExtension : ''));

        $targetStorage = Storage::disk($targetDisk);
        $stream = $tempStorage->readStream($storedPath);

        if (is_resource($stream)) {
            try {
                $copied = $targetStorage->writeStream($targetPath, $stream);
            } finally {
                fclose($stream);
            }
        } else {
            $contents = $tempStorage->get($storedPath);
            if (! is_string($contents)) {
                throw new \RuntimeException('Failed to read temporary upload contents for promotion.');
            }

            $copied = $targetStorage->put($targetPath, $contents);
        }

        if (! $copied) {
            throw new \RuntimeException('Failed to promote temporary upload to permanent storage.');
        }

        $transactions->trackFile($targetDisk, $targetPath, $formId);

        if ($ledger !== null && $ledgerRecord instanceof TempUpload) {
            if ($ledgerRecord->status === TempUploadStatus::Clean) {
                $promotedRecord = $ledger->transition($ledgerRecord, TempUploadStatus::Promoted);
                $transactions->onRollback(function () use ($ledger, $promotedRecord): void {
                    $current = $this->findRecordById($promotedRecord->id, $promotedRecord->tenant_id);
                    if ($current instanceof TempUpload && $current->status === TempUploadStatus::Promoted) {
                        $ledger->transition($current, TempUploadStatus::Clean);
                    }
                });
            } elseif ($ledgerRecord->status === TempUploadStatus::Uploaded) {
                $transactions->afterCommit(function () use ($ledger, $ledgerRecord): void {
                    $current = $this->findRecordById($ledgerRecord->id, $ledgerRecord->tenant_id);
                    if ($current instanceof TempUpload && in_array($current->status, [TempUploadStatus::Uploaded, TempUploadStatus::Clean], true)) {
                        $ledger->transition($current, TempUploadStatus::Promoted);
                    }
                });
            }
        }

        $transactions->afterCommit(static function () use ($tempDisk, $storedPath, $metaPath, $formId): void {
            $cleanupStorage = Storage::disk($tempDisk);
            self::safeDelete($cleanupStorage, $storedPath, $tempDisk, $formId);
            self::safeDelete($cleanupStorage, $metaPath, $tempDisk, $formId);
        });

        return $targetPath;
    }

    public function pruneExpired(?int $olderThanHours = null): int
    {
        $hours = max(1, $olderThanHours ?? $this->defaultPruneAfterHours());
        $cutoff = CarbonImmutable::now('UTC')->subHours($hours)->getTimestamp();

        $tempDisk = $this->defaultTempDisk();
        $tempDir = $this->defaultTempDirectory();
        $storage = Storage::disk($tempDisk);

        $referencedFiles = [];
        $deletedFiles = [];
        /** @var list<array{0: string, 1: int|null}> $nonMetaCandidates */
        $nonMetaCandidates = [];
        $deletedCount = 0;

        $entries = $this->listTempEntries($storage, $tempDir);

        foreach ($entries as [$filePath, $attrTimestamp]) {
            if (! str_ends_with($filePath, '.meta.json')) {
                $nonMetaCandidates[] = [$filePath, $attrTimestamp];

                continue;
            }

            try {
                $rawMeta = $storage->get($filePath);
            } catch (\Throwable) {
                continue;
            }

            $meta = is_string($rawMeta) ? json_decode($rawMeta, true) : null;
            $storedPath = is_array($meta) && is_string($meta['storedPath'] ?? null)
                ? $this->normalizePath($meta['storedPath'])
                : null;

            $timestamp = null;
            if (is_array($meta) && is_string($meta['createdAt'] ?? null) && $meta['createdAt'] !== '') {
                try {
                    $timestamp = CarbonImmutable::parse($meta['createdAt'], 'UTC')->getTimestamp();
                } catch (\Throwable) {
                    $timestamp = null;
                }
            }

            $timestamp ??= $attrTimestamp;
            if ($timestamp === null) {
                try {
                    $timestamp = $storage->lastModified($filePath);
                } catch (\Throwable) {
                    continue;
                }
            }

            if ($timestamp <= $cutoff) {
                if ($storedPath !== null && $storedPath !== '') {
                    self::safeDelete($storage, $storedPath, $tempDisk, null);
                    $deletedFiles[$storedPath] = true;
                }

                if (self::safeDelete($storage, $filePath, $tempDisk, null)) {
                    $deletedCount++;
                }
            } elseif ($storedPath !== null && $storedPath !== '') {
                $referencedFiles[$storedPath] = true;
            }
        }

        foreach ($nonMetaCandidates as [$filePath, $attrTimestamp]) {
            if (isset($referencedFiles[$filePath]) || isset($deletedFiles[$filePath])) {
                continue;
            }

            $timestamp = $attrTimestamp;
            if ($timestamp === null) {
                try {
                    $timestamp = $storage->lastModified($filePath);
                } catch (\Throwable) {
                    continue;
                }
            }

            if ($timestamp <= $cutoff && self::safeDelete($storage, $filePath, $tempDisk, null)) {
                $deletedCount++;
            }
        }

        return $deletedCount;
    }

    /**
     * Stream recursive directory contents using Flysystem attributes to avoid per-file HEAD calls.
     *
     * @return \Generator<int, array{0: string, 1: int|null}>
     */
    private function listTempEntries(Filesystem $storage, string $tempDir): \Generator
    {
        if ($storage instanceof FilesystemAdapter) {
            try {
                foreach ($storage->getDriver()->listContents($tempDir, true) as $attributes) {
                    if ($attributes->isFile()) {
                        yield [$this->normalizePath($attributes->path()), $attributes->lastModified()];
                    }
                }
            } catch (\Throwable) {
                return;
            }

            return;
        }

        try {
            if (! $storage->exists($tempDir)) {
                return;
            }

            foreach ($storage->allFiles($tempDir) as $path) {
                yield [$this->normalizePath($path), null];
            }
        } catch (\Throwable) {
            return;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readVerifiedMetadata(string $token, ?string $normalizedTenantId = null, ?string $tenantSegment = null): array
    {
        $uuid = $this->extractUuid($token);

        if ($tenantSegment !== null && $tenantSegment !== '') {
            if (preg_match(self::TENANT_SEGMENT_PATTERN, $tenantSegment) !== 1) {
                throw new InvalidUploadTokenException('The requested upload could not be found.');
            }

            if ($normalizedTenantId !== null) {
                $expectedSegment = TenantContext::pathSegment($normalizedTenantId);
                if ($expectedSegment === null || ! hash_equals($expectedSegment, $tenantSegment)) {
                    throw new InvalidUploadTokenException('The requested upload could not be found.');
                }
            }

            $segment = $tenantSegment;
        } else {
            $segment = TenantContext::pathSegment($normalizedTenantId);
        }

        $tempDisk = $this->defaultTempDisk();
        $baseDir = $this->defaultTempDirectory();
        $metaDir = $segment !== null ? $this->normalizePath($baseDir.'/'.$segment) : $baseDir;
        $metaPath = $this->normalizePath($metaDir.'/'.$uuid.'.meta.json');
        $storage = Storage::disk($tempDisk);

        if (! $storage->exists($metaPath)) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        $rawMeta = $storage->get($metaPath);
        if (! is_string($rawMeta) || $rawMeta === '') {
            throw new InvalidUploadTokenException('The requested upload metadata is unreadable.');
        }

        $decoded = json_decode($rawMeta, true);
        if (! is_array($decoded)) {
            throw new InvalidUploadTokenException('The requested upload metadata is invalid.');
        }

        /** @var array<string, mixed> $decoded */
        $cutoff = CarbonImmutable::now('UTC')->subHours(max(1, $this->defaultPruneAfterHours()))->getTimestamp();
        $createdAt = $decoded['createdAt'] ?? null;
        if (is_string($createdAt) && $createdAt !== '') {
            try {
                $createdTimestamp = CarbonImmutable::parse($createdAt, 'UTC')->getTimestamp();
            } catch (\Throwable) {
                throw new InvalidUploadTokenException('The requested upload metadata is invalid.');
            }
        } else {
            try {
                $createdTimestamp = $storage->lastModified($metaPath);
            } catch (\Throwable) {
                throw new InvalidUploadTokenException('The requested upload could not be found.');
            }
        }

        if ($createdTimestamp <= $cutoff) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        $storedPath = is_string($decoded['storedPath'] ?? null) ? $this->normalizePath($decoded['storedPath']) : '';
        if (
            $storedPath === ''
            || str_contains('/'.$storedPath.'/', '/../')
            || $this->normalizePath(dirname($storedPath)) !== $metaDir
        ) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        $resolvedDisk = $this->resolveDiskFromMeta($decoded);
        $fileStorage = Storage::disk($resolvedDisk);

        if (! $fileStorage->exists($storedPath)) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        $decoded['disk'] = $resolvedDisk;
        $decoded['storedPath'] = $storedPath;
        $decoded['name'] = is_string($decoded['originalName'] ?? null) ? $decoded['originalName'] : '';

        return $decoded;
    }

    private function tenantMatches(mixed $metaTenantId, ?string $expectedTenantId): bool
    {
        if ($metaTenantId === null) {
            return $expectedTenantId === null;
        }

        if (! is_int($metaTenantId) && ! is_string($metaTenantId)) {
            return false;
        }

        if (is_string($metaTenantId) && trim($metaTenantId) === '') {
            return false;
        }

        try {
            $normalizedMeta = TenantContext::normalize($metaTenantId);
        } catch (\Throwable) {
            return false;
        }

        if ($normalizedMeta === null) {
            return false;
        }

        return $expectedTenantId !== null && hash_equals($normalizedMeta, $expectedTenantId);
    }

    private function extractUuid(string $token): string
    {
        if (preg_match(self::TOKEN_PATTERN, $token, $matches) !== 1) {
            throw new InvalidUploadTokenException('Invalid upload token.');
        }

        return strtolower($matches[1]);
    }

    private function assertSafeExtension(string $originalName, string $clientExtension, string $guessedExtension): void
    {
        $lowerBase = strtolower(basename($originalName));
        if (
            in_array($lowerBase, ['.htaccess', '.htpasswd', '.user.ini', 'user.ini'], true)
            || str_ends_with($lowerBase, '.user.ini')
        ) {
            throw ValidationException::withMessages([
                'file' => ['This file type is not permitted.'],
            ]);
        }

        if ($clientExtension !== '' && in_array($clientExtension, self::BLOCKED_EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                'file' => ['Executable or active file extensions are not permitted.'],
            ]);
        }

        if ($guessedExtension !== '' && in_array($guessedExtension, self::BLOCKED_EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                'file' => ['Executable or active file types are not permitted.'],
            ]);
        }
    }

    private function detectMimeType(UploadedFile $file): string
    {
        $realPath = $file->getRealPath();
        if (is_string($realPath) && $realPath !== '' && is_file($realPath)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = $finfo->file($realPath);
            if (is_string($detected) && $detected !== '') {
                return strtolower(trim($detected));
            }
        }

        $mime = $file->getMimeType();

        return is_string($mime) && $mime !== '' ? strtolower(trim($mime)) : 'application/octet-stream';
    }

    /**
     * @param  list<string>  $acceptedTypes
     */
    private function matchesAcceptedTypes(
        string $mime,
        string $clientExtension,
        string $guessedExtension,
        array $acceptedTypes,
    ): bool {
        foreach ($acceptedTypes as $rawRule) {
            $rule = strtolower(trim($rawRule));
            if ($rule === '' || $rule === '*/*' || $rule === '*') {
                return true;
            }

            if (str_ends_with($rule, '/*')) {
                $prefix = substr($rule, 0, -1);
                if (str_starts_with($mime, $prefix)) {
                    return true;
                }

                continue;
            }

            if (str_starts_with($rule, '.')) {
                $ext = ltrim($rule, '.');
                if (
                    $ext !== ''
                    && ($clientExtension === $ext || $guessedExtension === $ext)
                    && $this->mimeAgreesWithExtension($mime, $guessedExtension, $ext)
                ) {
                    return true;
                }

                continue;
            }

            if (str_contains($rule, '/')) {
                if ($mime === $rule) {
                    return true;
                }

                continue;
            }

            if (
                ($clientExtension === $rule || $guessedExtension === $rule)
                && $this->mimeAgreesWithExtension($mime, $guessedExtension, $rule)
            ) {
                return true;
            }
        }

        return false;
    }

    private function mimeAgreesWithExtension(string $mime, string $guessedExtension, string $ext): bool
    {
        if ($guessedExtension !== '' && $guessedExtension === $ext) {
            return true;
        }

        if ($mime === '' || $mime === 'application/octet-stream') {
            return false;
        }

        return match ($ext) {
            'jpg', 'jpeg' => in_array($mime, ['image/jpeg', 'image/pjpeg'], true),
            'tif', 'tiff' => $mime === 'image/tiff',
            'png' => $mime === 'image/png',
            'gif' => $mime === 'image/gif',
            'webp' => $mime === 'image/webp',
            'avif' => $mime === 'image/avif',
            'pdf' => $mime === 'application/pdf',
            'csv' => in_array($mime, ['text/csv', 'text/plain', 'application/csv', 'text/x-csv'], true),
            'json' => in_array($mime, ['application/json', 'text/json', 'text/plain'], true),
            'md' => in_array($mime, ['text/markdown', 'text/x-markdown', 'text/plain'], true),
            'txt' => str_starts_with($mime, 'text/'),
            'zip' => $mime === 'application/zip',
            'docx' => in_array($mime, ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'], true),
            'xlsx' => in_array($mime, ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'], true),
            'pptx' => in_array($mime, ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'], true),
            default => false,
        };
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function extractImageDimensions(UploadedFile $file, string $mime): array
    {
        if (! str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
            return [null, null];
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
            return [null, null];
        }

        $info = @getimagesize($realPath);
        if (! is_array($info)) {
            return [null, null];
        }

        $width = $info[0] > 0 ? $info[0] : null;
        $height = $info[1] > 0 ? $info[1] : null;

        return [$width, $height];
    }

    private function sanitizeOriginalName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', $base) ?? 'upload';
        $trimmed = trim($cleaned);

        return $trimmed !== '' ? Str::substr($trimmed, 0, 255) : 'upload';
    }

    private function resolveSafeStorageExtension(string $guessedExtension, string $clientExtension): string
    {
        if ($this->isSafeStorageExtension($guessedExtension)) {
            return $guessedExtension;
        }

        if ($this->isSafeStorageExtension($clientExtension)) {
            return $clientExtension;
        }

        return '';
    }

    private function isSafeStorageExtension(string $extension): bool
    {
        return $extension !== ''
            && preg_match('/^[a-z0-9]{1,10}$/', $extension) === 1
            && ! in_array($extension, self::BLOCKED_EXTENSIONS, true);
    }

    private function buildPreviewUrl(string $formId, string $token, ?string $tenantSegment = null): ?string
    {
        try {
            if (! Route::has('form-builder.uploads.preview')) {
                return null;
            }

            $ttlMinutes = $this->defaultPreviewTtlMinutes();
            $parameters = ['formKey' => $formId, 'token' => $token];
            if ($tenantSegment !== null && $tenantSegment !== '') {
                $parameters['ts'] = $tenantSegment;
            }

            return URL::temporarySignedRoute(
                'form-builder.uploads.preview',
                CarbonImmutable::now('UTC')->addMinutes($ttlMinutes),
                $parameters,
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function resolveDiskFromMeta(array $metadata): string
    {
        $disk = $metadata['disk'] ?? null;

        return is_string($disk) && $disk !== '' ? $disk : $this->defaultTempDisk();
    }

    private function metaPathForUuid(string $uuid, string $storedPath): string
    {
        $dir = $storedPath !== '' ? dirname($storedPath) : $this->defaultTempDirectory();
        if ($dir === '.' || $dir === '') {
            $dir = $this->defaultTempDirectory();
        }

        return $this->normalizePath($dir.'/'.$uuid.'.meta.json');
    }

    private function normalizeDirectory(string $directory, string $fallback = 'form-builder/tmp'): string
    {
        if (str_contains($directory, "\0")) {
            throw new InvalidArgumentException('Upload directory must not contain null bytes.');
        }

        $normalized = trim($this->normalizePath($directory), '/');
        if ($normalized === '') {
            return $fallback;
        }

        if (str_contains('/'.$normalized.'/', '/../')) {
            throw new InvalidArgumentException('Upload directory must not contain path traversal segments.');
        }

        return $normalized;
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $collapsed = preg_replace('#/+#', '/', $normalized);

        return is_string($collapsed) ? $collapsed : $normalized;
    }

    private function defaultTempDisk(): string
    {
        $disk = $this->readConfig('form-builder.uploads.temp_disk', 'local');

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }

    private function defaultPermanentDisk(): string
    {
        $disk = $this->readConfig('filesystems.default', 'local');

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }

    private function defaultTempDirectory(): string
    {
        $dir = $this->readConfig('form-builder.uploads.temp_directory', 'form-builder/tmp');

        return $this->normalizeDirectory(is_string($dir) ? $dir : 'form-builder/tmp');
    }

    private function defaultMaxSizeKb(): int
    {
        $max = $this->readConfig('form-builder.uploads.max_size_kb', 10240);

        return is_int($max) && $max > 0 ? $max : (is_numeric($max) && (int) $max > 0 ? (int) $max : 10240);
    }

    private function defaultPruneAfterHours(): int
    {
        $hours = $this->readConfig('form-builder.uploads.prune_after_hours', 24);

        return is_int($hours) && $hours > 0 ? $hours : (is_numeric($hours) && (int) $hours > 0 ? (int) $hours : 24);
    }

    private function defaultPreviewTtlMinutes(): int
    {
        $minutes = $this->readConfig('form-builder.uploads.preview_ttl_minutes', 30);

        return is_int($minutes) && $minutes > 0 ? $minutes : (is_numeric($minutes) && (int) $minutes > 0 ? (int) $minutes : 30);
    }

    private function defaultAspectRatioTolerance(): float
    {
        $tolerance = $this->readConfig('form-builder.uploads.image_aspect_tolerance', 0.02);

        return is_numeric($tolerance) && is_finite((float) $tolerance) && (float) $tolerance >= 0.0
            ? (float) $tolerance
            : 0.02;
    }

    /**
     * @param  array<string, mixed>|null  $scanOverrides
     */
    private function defaultRequireClean(?FileScanningConfig $scanConfig = null, ?array $scanOverrides = null): bool
    {
        if (is_array($scanOverrides) && array_key_exists('require_clean', $scanOverrides) && $scanOverrides['require_clean'] !== null) {
            return (bool) $scanOverrides['require_clean'];
        }

        if ($scanConfig?->requireClean !== null) {
            return $scanConfig->requireClean;
        }

        return (bool) $this->readConfig('form-builder.file_scanning.require_clean', true);
    }

    /**
     * @param  array<string, mixed>|null  $scanOverrides
     */
    private function defaultScanningEnabled(?FileScanningConfig $scanConfig = null, ?array $scanOverrides = null): bool
    {
        if (is_array($scanOverrides) && array_key_exists('enabled', $scanOverrides) && $scanOverrides['enabled'] !== null) {
            return (bool) $scanOverrides['enabled'];
        }

        if ($scanConfig?->enabled !== null) {
            return $scanConfig->enabled;
        }

        return (bool) $this->readConfig('form-builder.file_scanning.enabled', false);
    }

    private function computeSha256(string $path): ?string
    {
        $hash = @hash_file('sha256', $path);

        return is_string($hash) && strlen($hash) === 64 ? strtolower($hash) : null;
    }

    private function detectClientMime(UploadedFile $file): ?string
    {
        $trimmed = strtolower(trim($file->getClientMimeType()));

        return $trimmed !== '' ? $this->truncateString($trimmed, 255) : null;
    }

    private function truncateString(string $value, int $maxLength): string
    {
        return strlen($value) > $maxLength ? substr($value, 0, $maxLength) : $value;
    }

    private function newTempUploadModel(TempUploadRepositoryContract $ledger): TempUpload
    {
        $model = new TempUpload;
        if ($ledger instanceof TempUploadLedger) {
            $model->setTable($ledger->tableName());
        }

        return $model;
    }

    private function translatedUploadMessage(string $key, string $fallback): string
    {
        if (! $this->container->bound('translator')) {
            return $fallback;
        }

        $translated = $this->container->make('translator')->get($key);

        return is_string($translated) && $translated !== '' && $translated !== $key ? $translated : $fallback;
    }

    private function imageProcessor(): ImageProcessor
    {
        return $this->container->bound(ImageProcessor::class)
            ? $this->container->make(ImageProcessor::class)
            : new ImageProcessor;
    }

    private function readConfig(string $key, mixed $default): mixed
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $config = $this->container->make('config');

        return $config->get($key, $default);
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $dispatcher = $this->container->make('events');
        $dispatcher->dispatch($event);
    }

    private static function safeDelete(Filesystem $storage, string $path, string $disk, ?string $formId): bool
    {
        if ($path === '') {
            return false;
        }

        try {
            $deleted = $storage->delete($path);
            if (! $deleted) {
                self::logWarning('Failed to delete temporary form upload.', [
                    'disk' => $disk,
                    'path' => $path,
                    'form_id' => $formId,
                ]);
            }

            return $deleted;
        } catch (\Throwable $exception) {
            self::logWarning('Exception while deleting temporary form upload.', [
                'disk' => $disk,
                'path' => $path,
                'form_id' => $formId,
                'exception' => $exception::class,
                'code' => $exception->getCode(),
            ]);

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private static function logWarning(string $message, array $context): void
    {
        try {
            if (IlluminateContainer::getInstance()->bound('log')) {
                Log::warning($message, $context);
            }
        } catch (\Throwable) {
            // Logging failure must never break upload cleanup or mask primary exceptions.
        }
    }
}
