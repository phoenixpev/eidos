<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Closure;
use Eidos\Forms\Contracts\MediaLibraryAdapterContract;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Exceptions\UploadScanBlockedException;
use Eidos\Forms\Forms\Config\FileScanningConfig;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\Media\MediaAdapterManager;
use Eidos\Forms\Persistence\Media\MediaReference;
use Eidos\Forms\Persistence\Media\MediaUploadMeta;
use Eidos\Forms\Scanning\ScanCoordinator;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class MediaPromotionCoordinator
{
    private const TOKEN_PATTERN = '/^tmp_([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i';

    public function __construct(
        private readonly TempUploadStore $tempUploads,
        private readonly MediaAdapterManager $mediaAdapters,
        private readonly ?ScanCoordinator $scanCoordinator = null,
    ) {}

    /**
     * Promote a single temporary upload through the configured or requested media adapter.
     *
     * @param  array<string, mixed>  $customProperties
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
        ?Model $model = null,
        ?string $adapter = null,
        ?string $collection = null,
        array $customProperties = [],
        ?FileScanningConfig $scanConfig = null,
        ?array $scanOverrides = null,
    ): MediaReference {
        $result = $this->promoteSingle(
            token: $token,
            ownerKey: $ownerKey,
            formId: $formId,
            fieldPath: $fieldPath,
            disk: $disk,
            directory: $directory,
            transactions: $transactions,
            tenantId: $tenantId,
            model: $model,
            adapter: $adapter,
            collection: $collection,
            customProperties: $customProperties,
            deferUploadedLedgerTransition: false,
            scanConfig: $scanConfig,
            scanOverrides: $scanOverrides,
        );

        return $result['reference'];
    }

    /**
     * @param  array<string, mixed>  $customProperties
     * @param  array<string, mixed>|null  $scanOverrides
     * @return array{
     *     reference: MediaReference,
     *     uploadId: string|null,
     *     promotedLedgerRecord: TempUpload|null,
     *     deferredLedgerPromotion: (Closure(): void)|null,
     * }
     */
    private function promoteSingle(
        string $token,
        string $ownerKey,
        string $formId,
        string $fieldPath,
        ?string $disk,
        ?string $directory,
        FormTransactionManager $transactions,
        int|string|null $tenantId,
        ?Model $model,
        ?string $adapter,
        ?string $collection,
        array $customProperties,
        bool $deferUploadedLedgerTransition,
        ?FileScanningConfig $scanConfig = null,
        ?array $scanOverrides = null,
    ): array {
        $uuid = $this->extractUuid($token);
        $metadata = $this->tempUploads->find($token, $ownerKey, $formId, $tenantId);

        if (! is_string($metadata['fieldPath'] ?? null) || ! hash_equals($metadata['fieldPath'], $fieldPath)) {
            throw new InvalidUploadTokenException('The upload token does not match the target field.');
        }

        $coordinator = $this->resolveScanCoordinator();
        if ($coordinator !== null) {
            $settings = $coordinator->resolveSettings($scanConfig, $scanOverrides);
            $scanningEnabled = $settings['enabled'];
            $requireClean = $settings['require_clean'];
        } else {
            $scanFlags = $this->tempUploads->resolveEffectiveScanFlags($scanConfig, $scanOverrides);
            $scanningEnabled = $scanFlags['enabled'];
            $requireClean = $scanFlags['require_clean'];
        }

        $ledger = $this->tempUploads->getLedger();
        $ledgerAvailable = $ledger !== null && $ledger->isAvailable();

        if ($scanningEnabled && $requireClean && ! $ledgerAvailable) {
            throw UploadScanBlockedException::failed($fieldPath, null, 'ledger_unavailable');
        }

        $ledgerRecord = null;
        if ($ledger !== null && $ledgerAvailable) {
            $ledgerRecord = $this->tempUploads->findRecord($token, $ownerKey, $formId, $fieldPath, $tenantId);

            if ($scanningEnabled && $requireClean && $coordinator === null) {
                throw UploadScanBlockedException::failed($fieldPath, $ledgerRecord?->id, 'scanner_coordinator_unavailable');
            }

            if ($ledgerRecord === null && $scanningEnabled) {
                throw new InvalidUploadTokenException('The requested upload could not be found.');
            }

            if ($ledgerRecord !== null && $coordinator !== null) {
                $mustGate = $scanningEnabled
                    || ! in_array($ledgerRecord->status, [TempUploadStatus::Uploaded, TempUploadStatus::Clean], true)
                    || ($ledgerRecord->status === TempUploadStatus::Uploaded && $ledgerRecord->scan_status === 'pending');

                if ($mustGate) {
                    $effectiveOverrides = (! $scanningEnabled && $ledgerRecord->status === TempUploadStatus::Uploaded && $ledgerRecord->scan_status === 'pending')
                        ? [...($scanOverrides ?? []), 'enabled' => true]
                        : $scanOverrides;
                    $ledgerRecord = $coordinator->assertPromotable(
                        $ledgerRecord,
                        $fieldPath,
                        config: $scanConfig,
                        overrides: $effectiveOverrides,
                    );
                }
            }
        }

        $meta = MediaUploadMeta::fromTempMetadata(
            metadata: $metadata,
            targetDisk: $disk,
            targetDirectory: $directory,
            collection: $collection,
            customProperties: $customProperties,
        );

        $tempStorage = Storage::disk($meta->tempDisk);
        if ($meta->tempPath === '' || ! $tempStorage->exists($meta->tempPath)) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        $sourcePath = $this->resolveLocalSourcePath($meta->tempDisk, $meta->tempPath);
        $mediaAdapter = $this->resolveAdapter($adapter);

        $reference = $mediaAdapter->store($sourcePath, $meta, $model, $transactions);
        $promotedLedgerRecord = null;
        $deferredLedgerPromotion = null;

        if ($ledger !== null && $ledgerRecord instanceof TempUpload) {
            if ($ledgerRecord->status === TempUploadStatus::Clean) {
                $promotedRecord = $ledger->transition($ledgerRecord, TempUploadStatus::Promoted);
                $promotedLedgerRecord = $promotedRecord;
                $tempUploads = $this->tempUploads;

                $transactions->onRollback(static function () use ($ledger, $promotedRecord, $tempUploads): void {
                    self::revertPromotedRecord($ledger, $promotedRecord, $tempUploads);
                });
            } elseif ($ledgerRecord->status === TempUploadStatus::Uploaded) {
                $tempUploads = $this->tempUploads;
                $promoteUploaded = static function () use ($ledger, $ledgerRecord, $tempUploads): void {
                    $current = $tempUploads->findRecordById($ledgerRecord->id, $ledgerRecord->tenant_id);
                    if ($current instanceof TempUpload && in_array($current->status, [TempUploadStatus::Uploaded, TempUploadStatus::Clean], true)) {
                        $ledger->transition($current, TempUploadStatus::Promoted);
                    }
                };

                if ($deferUploadedLedgerTransition) {
                    $deferredLedgerPromotion = $promoteUploaded;
                } else {
                    $transactions->afterCommit($promoteUploaded);
                }
            }
        }

        $metaPath = $this->metaPathForUuid($uuid, $meta->tempPath);
        $tempDisk = $meta->tempDisk;
        $tempPath = $meta->tempPath;
        $uploadId = $ledgerRecord?->id;
        $normalizedTenantId = $ledgerRecord !== null ? $ledgerRecord->tenant_id : TenantContext::normalize($tenantId);

        $transactions->afterCommit(static function () use ($tempDisk, $tempPath, $metaPath, $formId, $uploadId, $normalizedTenantId): void {
            $cleanupStorage = Storage::disk($tempDisk);
            self::safeDelete($cleanupStorage, $tempPath, $tempDisk, $formId, $uploadId, $normalizedTenantId);
            self::safeDelete($cleanupStorage, $metaPath, $tempDisk, $formId, $uploadId, $normalizedTenantId);
        });

        return [
            'reference' => $reference,
            'uploadId' => $uploadId,
            'promotedLedgerRecord' => $promotedLedgerRecord,
            'deferredLedgerPromotion' => $deferredLedgerPromotion,
        ];
    }

    /**
     * Promote multiple temporary uploads and roll back previously promoted items if any item fails.
     *
     * @param  list<string>  $tokens
     * @param  array<string, mixed>  $customProperties
     * @param  array<string, mixed>|null  $scanOverrides
     * @return list<MediaReference>
     */
    public function promoteMany(
        array $tokens,
        string $ownerKey,
        string $formId,
        string $fieldPath,
        ?string $disk,
        ?string $directory,
        FormTransactionManager $transactions,
        int|string|null $tenantId = null,
        ?Model $model = null,
        ?string $adapter = null,
        ?string $collection = null,
        array $customProperties = [],
        ?FileScanningConfig $scanConfig = null,
        ?array $scanOverrides = null,
    ): array {
        $mediaAdapter = $this->resolveAdapter($adapter);

        if ($transactions->isActive()) {
            /** @var list<MediaReference> $promoted */
            $promoted = $transactions->run(
                fn (): array => $this->runPromoteBatch(
                    tokens: $tokens,
                    ownerKey: $ownerKey,
                    formId: $formId,
                    fieldPath: $fieldPath,
                    disk: $disk,
                    directory: $directory,
                    transactions: $transactions,
                    mediaAdapter: $mediaAdapter,
                    tenantId: $tenantId,
                    model: $model,
                    adapter: $adapter,
                    collection: $collection,
                    customProperties: $customProperties,
                    rollbackManually: false,
                    scanConfig: $scanConfig,
                    scanOverrides: $scanOverrides,
                ),
            );

            return $promoted;
        }

        return $this->runPromoteBatch(
            tokens: $tokens,
            ownerKey: $ownerKey,
            formId: $formId,
            fieldPath: $fieldPath,
            disk: $disk,
            directory: $directory,
            transactions: $transactions,
            mediaAdapter: $mediaAdapter,
            tenantId: $tenantId,
            model: $model,
            adapter: $adapter,
            collection: $collection,
            customProperties: $customProperties,
            rollbackManually: true,
            scanConfig: $scanConfig,
            scanOverrides: $scanOverrides,
        );
    }

    /**
     * @param  list<string>  $tokens
     * @param  array<string, mixed>  $customProperties
     * @param  array<string, mixed>|null  $scanOverrides
     * @return list<MediaReference>
     */
    private function runPromoteBatch(
        array $tokens,
        string $ownerKey,
        string $formId,
        string $fieldPath,
        ?string $disk,
        ?string $directory,
        FormTransactionManager $transactions,
        MediaLibraryAdapterContract $mediaAdapter,
        int|string|null $tenantId,
        ?Model $model,
        ?string $adapter,
        ?string $collection,
        array $customProperties,
        bool $rollbackManually,
        ?FileScanningConfig $scanConfig = null,
        ?array $scanOverrides = null,
    ): array {
        /** @var list<array{reference: MediaReference, uploadId: string|null}> $promotedEntries */
        $promotedEntries = [];
        /** @var list<TempUpload> $promotedLedgerRecords */
        $promotedLedgerRecords = [];
        /** @var list<array{uploadId: string|null, callback: Closure(): void}> $deferredLedgerPromotions */
        $deferredLedgerPromotions = [];
        $ledger = $this->tempUploads->getLedger();

        $logTenantId = null;
        try {
            $logTenantId = TenantContext::normalize($tenantId);
        } catch (Throwable) {
            // Leave null for logging; tempUploads->find() will throw the canonical exception.
        }

        try {
            foreach ($tokens as $token) {
                $result = $this->promoteSingle(
                    token: $token,
                    ownerKey: $ownerKey,
                    formId: $formId,
                    fieldPath: $fieldPath,
                    disk: $disk,
                    directory: $directory,
                    transactions: $transactions,
                    tenantId: $tenantId,
                    model: $model,
                    adapter: $adapter,
                    collection: $collection,
                    customProperties: $customProperties,
                    deferUploadedLedgerTransition: $rollbackManually,
                    scanConfig: $scanConfig,
                    scanOverrides: $scanOverrides,
                );

                $promotedEntries[] = [
                    'reference' => $result['reference'],
                    'uploadId' => $result['uploadId'],
                ];

                if ($result['promotedLedgerRecord'] instanceof TempUpload) {
                    $promotedLedgerRecords[] = $result['promotedLedgerRecord'];
                }

                if ($result['deferredLedgerPromotion'] instanceof Closure) {
                    $deferredLedgerPromotions[] = [
                        'uploadId' => $result['uploadId'],
                        'callback' => $result['deferredLedgerPromotion'],
                    ];
                }
            }
        } catch (Throwable $exception) {
            if ($rollbackManually) {
                if ($ledger !== null) {
                    foreach (array_reverse($promotedLedgerRecords) as $record) {
                        self::revertPromotedRecord($ledger, $record, $this->tempUploads, $formId);
                    }
                }

                foreach (array_reverse($promotedEntries) as $entry) {
                    $reference = $entry['reference'];
                    try {
                        $mediaAdapter->delete($reference);
                    } catch (Throwable $cleanupException) {
                        self::logWarning('Failed to roll back promoted media item.', [
                            'adapter' => $reference->adapter,
                            'disk' => $reference->disk,
                            'path' => $reference->path,
                            'id' => $reference->id,
                            'upload_id' => $entry['uploadId'],
                            'tenant_id' => $logTenantId,
                            'form_id' => $formId,
                            'exception' => $cleanupException::class,
                            'code' => $cleanupException->getCode(),
                        ]);
                    }
                }
            }

            throw $exception;
        }

        if ($rollbackManually) {
            foreach ($deferredLedgerPromotions as $deferred) {
                try {
                    ($deferred['callback'])();
                } catch (Throwable $transitionException) {
                    self::logWarning('Failed to transition promoted upload ledger record.', [
                        'upload_id' => $deferred['uploadId'],
                        'tenant_id' => $logTenantId,
                        'form_id' => $formId,
                        'exception' => $transitionException::class,
                        'code' => $transitionException->getCode(),
                    ]);
                }
            }
        }

        return array_map(
            static fn (array $entry): MediaReference => $entry['reference'],
            $promotedEntries,
        );
    }

    public function resolveAdapter(?string $adapter = null): MediaLibraryAdapterContract
    {
        $resolved = $this->mediaAdapters->driver($adapter);
        if (! $resolved instanceof MediaLibraryAdapterContract) {
            throw new \RuntimeException('Configured media adapter must implement '.MediaLibraryAdapterContract::class.'.');
        }

        return $resolved;
    }

    private function resolveScanCoordinator(): ?ScanCoordinator
    {
        return $this->scanCoordinator ?? $this->tempUploads->getScanCoordinator();
    }

    private static function revertPromotedRecord(
        TempUploadRepositoryContract $ledger,
        TempUpload $promotedRecord,
        TempUploadStore $tempUploads,
        ?string $formId = null,
    ): void {
        try {
            $current = $tempUploads->findRecordById($promotedRecord->id, $promotedRecord->tenant_id);
            if ($current instanceof TempUpload && $current->status === TempUploadStatus::Promoted) {
                $ledger->transition($current, TempUploadStatus::Clean);
            }
        } catch (Throwable $cleanupException) {
            self::logWarning('Failed to revert promoted upload ledger record during rollback.', [
                'upload_id' => $promotedRecord->id,
                'tenant_id' => $promotedRecord->tenant_id,
                'form_id' => $formId ?? $promotedRecord->form_key,
                'exception' => $cleanupException::class,
                'code' => $cleanupException->getCode(),
            ]);
        }
    }

    private function extractUuid(string $token): string
    {
        if (preg_match(self::TOKEN_PATTERN, $token, $matches) !== 1) {
            throw new InvalidUploadTokenException('Invalid upload token.');
        }

        return strtolower($matches[1]);
    }

    private function resolveLocalSourcePath(string $tempDisk, string $tempPath): string
    {
        try {
            $candidate = Storage::disk($tempDisk)->path($tempPath);
        } catch (Throwable) {
            return '';
        }

        return $candidate !== '' && is_file($candidate) && is_readable($candidate)
            ? $candidate
            : '';
    }

    private function metaPathForUuid(string $uuid, string $storedPath): string
    {
        $normalized = str_replace('\\', '/', $storedPath);
        $dir = dirname($normalized);
        $prefix = $dir !== '' && $dir !== '.' ? $dir.'/' : '';

        return $prefix.$uuid.'.meta.json';
    }

    private static function safeDelete(
        Filesystem $storage,
        string $path,
        string $disk,
        string $formId,
        ?string $uploadId = null,
        ?string $tenantId = null,
    ): void {
        if ($path === '') {
            return;
        }

        try {
            if (! $storage->delete($path)) {
                self::logWarning('Failed to delete temporary form upload after promotion.', [
                    'disk' => $disk,
                    'path' => $path,
                    'form_id' => $formId,
                    'upload_id' => $uploadId,
                    'tenant_id' => $tenantId,
                ]);
            }
        } catch (Throwable $exception) {
            self::logWarning('Exception while deleting temporary form upload after promotion.', [
                'disk' => $disk,
                'path' => $path,
                'form_id' => $formId,
                'upload_id' => $uploadId,
                'tenant_id' => $tenantId,
                'exception' => $exception::class,
                'code' => $exception->getCode(),
            ]);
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
        } catch (Throwable) {
            // Logging failure must never mask the primary exception.
        }
    }
}
