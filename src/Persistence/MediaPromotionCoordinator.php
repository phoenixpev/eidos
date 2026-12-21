<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Eidos\Forms\Contracts\MediaLibraryAdapterContract;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Persistence\Media\MediaAdapterManager;
use Eidos\Forms\Persistence\Media\MediaReference;
use Eidos\Forms\Persistence\Media\MediaUploadMeta;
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
    ) {}

    /**
     * Promote a single temporary upload through the configured or requested media adapter.
     *
     * @param  array<string, mixed>  $customProperties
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
    ): MediaReference {
        $uuid = $this->extractUuid($token);
        $metadata = $this->tempUploads->find($token, $ownerKey, $formId, $tenantId);

        if (! is_string($metadata['fieldPath'] ?? null) || ! hash_equals($metadata['fieldPath'], $fieldPath)) {
            throw new InvalidUploadTokenException('The upload token does not match the target field.');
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

        $metaPath = $this->metaPathForUuid($uuid, $meta->tempPath);
        $tempDisk = $meta->tempDisk;
        $tempPath = $meta->tempPath;

        $transactions->afterCommit(static function () use ($tempDisk, $tempPath, $metaPath, $formId): void {
            $cleanupStorage = Storage::disk($tempDisk);
            self::safeDelete($cleanupStorage, $tempPath, $tempDisk, $formId);
            self::safeDelete($cleanupStorage, $metaPath, $tempDisk, $formId);
        });

        return $reference;
    }

    /**
     * Promote multiple temporary uploads and roll back previously promoted items if any item fails.
     *
     * @param  list<string>  $tokens
     * @param  array<string, mixed>  $customProperties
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
        );
    }

    /**
     * @param  list<string>  $tokens
     * @param  array<string, mixed>  $customProperties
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
    ): array {
        /** @var list<MediaReference> $promoted */
        $promoted = [];

        try {
            foreach ($tokens as $token) {
                $promoted[] = $this->promote(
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
                );
            }
        } catch (Throwable $exception) {
            if ($rollbackManually) {
                foreach (array_reverse($promoted) as $reference) {
                    try {
                        $mediaAdapter->delete($reference);
                    } catch (Throwable $cleanupException) {
                        self::logWarning('Failed to roll back promoted media item.', [
                            'adapter' => $reference->adapter,
                            'disk' => $reference->disk,
                            'path' => $reference->path,
                            'id' => $reference->id,
                            'form_id' => $formId,
                            'exception' => $cleanupException::class,
                            'code' => $cleanupException->getCode(),
                        ]);
                    }
                }
            }

            throw $exception;
        }

        return $promoted;
    }

    public function resolveAdapter(?string $adapter = null): MediaLibraryAdapterContract
    {
        $resolved = $this->mediaAdapters->driver($adapter);
        if (! $resolved instanceof MediaLibraryAdapterContract) {
            throw new \RuntimeException('Configured media adapter must implement '.MediaLibraryAdapterContract::class.'.');
        }

        return $resolved;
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
                ]);
            }
        } catch (Throwable $exception) {
            self::logWarning('Exception while deleting temporary form upload after promotion.', [
                'disk' => $disk,
                'path' => $path,
                'form_id' => $formId,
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
