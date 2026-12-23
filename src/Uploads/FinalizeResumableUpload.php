<?php

declare(strict_types=1);

namespace Eidos\Forms\Uploads;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Enums\UploadSessionStatus;
use Eidos\Forms\Events\ResumableUploadCompleted;
use Eidos\Forms\Events\TempUploadReceived;
use Eidos\Forms\Exceptions\ResumableUploadException;
use Eidos\Forms\Forms\Config\FileScanningConfig;
use Eidos\Forms\Jobs\FinalizeResumableUploadJob;
use Eidos\Forms\Models\FormUploadSession;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Scanning\ScanCoordinator;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use finfo;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

final class FinalizeResumableUpload
{
    private const int DEFAULT_SYNC_MAX_BYTES = 52_428_800; // 50 MiB

    private const int DEFAULT_MIME_SNIFF_BYTES = 4_096;

    private const int DEFAULT_PRUNE_AFTER_HOURS = 24;

    private const int STREAM_CHUNK_BYTES = 65_536;

    /** @var array<string, string> */
    private const array MIME_EXTENSION_MAP = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/avif' => 'avif',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/ogg' => 'ogg',
        'audio/webm' => 'webm',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'application/pdf' => 'pdf',
        'application/zip' => 'zip',
        'application/json' => 'json',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
    ];

    private readonly Container $container;

    public function __construct(
        private readonly ResumableUploadManager $manager,
        private readonly TempUploadRepositoryContract $ledger,
        private readonly ?ScanCoordinator $scanCoordinator = null,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Finalize a completed resumable upload synchronously or dispatch FinalizeResumableUploadJob when over threshold.
     *
     * @param  array<string, mixed>|null  $scanOverrides
     */
    public function finalize(
        FormUploadSession $session,
        CompleteUploadRequest $request,
        #[SensitiveParameter]
        ?string $ownerKey = null,
        ?FileScanningConfig $scanConfig = null,
        ?array $scanOverrides = null,
        bool $forceSync = false,
    ): TempUpload|FormUploadSession {
        if (! $forceSync && $session->upload_length > $this->syncMaxBytes()) {
            $this->claimCompleting($session);

            $effectiveScanOverrides = $this->mergeScanOverrides($scanConfig, $scanOverrides);

            $job = new FinalizeResumableUploadJob(
                sessionId: $session->id,
                tenantId: $session->tenant_id,
                parts: $request->parts,
                clientSha256: $request->clientSha256,
                acceptedTypes: $request->acceptedTypes,
                maxFileSizeBytes: $request->maxFileSizeBytes,
                checksumAlgorithm: $request->checksumAlgorithm,
                scanOverrides: $effectiveScanOverrides,
            );

            try {
                $this->dispatchJob($job);
            } catch (Throwable $exception) {
                $this->revertToActive($session);

                throw $exception;
            }

            return $session;
        }

        return $this->runFinalization($session, $request, $ownerKey, $scanConfig, $scanOverrides, alreadyClaimed: false);
    }

    /**
     * Execute the shared completion pipeline: verify length, stream SHA-256, sniff 4 KiB MIME, move to temp disk,
     * create form_temp_uploads row, and invoke ScanCoordinator::handleUploaded().
     *
     * @param  array<string, mixed>|null  $scanOverrides
     */
    public function runFinalization(
        FormUploadSession $session,
        CompleteUploadRequest $request,
        #[SensitiveParameter]
        ?string $ownerKey = null,
        ?FileScanningConfig $scanConfig = null,
        ?array $scanOverrides = null,
        bool $alreadyClaimed = false,
    ): TempUpload {
        $this->claimCompleting($session, $alreadyClaimed);

        $driver = $this->manager->driver($session->protocol);
        try {
            $completed = $driver instanceof S3MultipartUploadDriver
                ? $driver->completeAlreadyClaimed($session, $request)
                : $driver->complete($session, $request);
        } catch (ResumableUploadException $exception) {
            if (
                $session->status === UploadSessionStatus::Completing
                && in_array($exception->errorCode, [
                    FormErrorCode::UploadIncomplete->value,
                    FormErrorCode::ChecksumMismatch->value,
                ], true)
            ) {
                $this->revertToActive($session);
            }

            throw $exception;
        } catch (Throwable $exception) {
            if (! $alreadyClaimed && $session->status === UploadSessionStatus::Completing) {
                $sessionMeta = is_array($session->metadata) ? $session->metadata : [];
                if (($sessionMeta['s3_completed'] ?? false) === true) {
                    $this->markFailed($session, 'finalize_failed');
                } else {
                    $this->revertToActive($session);
                }
            }

            throw $exception;
        }

        if ($completed->size !== $session->upload_length) {
            $this->cleanupObject($completed, $session);
            $this->markFailed($session, 'size_mismatch');

            throw ResumableUploadException::checksumMismatch(
                'Finalized object size does not match declared upload length.',
                statusCode: 409,
                sessionId: $session->id,
            );
        }

        $meta = is_array($session->metadata) ? $session->metadata : [];
        $acceptedTypes = $request->acceptedTypes !== []
            ? $request->acceptedTypes
            : $this->extractStringList($meta['acceptedTypes'] ?? null);
        $expectedSha256 = $request->clientSha256 ?? $session->client_sha256;

        $tempDisk = $this->defaultTempDisk();
        $baseTempDir = $this->defaultTempDirectory();
        $tenantSegment = TenantContext::pathSegment($session->tenant_id);
        $tempDir = $tenantSegment !== null ? $this->normalizePath($baseTempDir.'/'.$tenantSegment) : $baseTempDir;
        $uuid = Str::uuid()->toString();
        $token = 'tmp_'.$uuid;

        $transferred = $this->inspectAndTransferObject(
            session: $session,
            completed: $completed,
            acceptedTypes: $acceptedTypes,
            expectedSha256: $expectedSha256,
            tempDisk: $tempDisk,
            tempDir: $tempDir,
            uuid: $uuid,
            alreadyClaimed: $alreadyClaimed,
        );

        $computedSha256 = $transferred['sha256'];
        $detectedMime = $transferred['mime'];
        $extension = $transferred['extension'];
        $targetPath = $transferred['targetPath'];
        $sidecarPath = $this->normalizePath($tempDir.'/'.$uuid.'.meta.json');

        $originalName = is_string($meta['filename'] ?? null) && $meta['filename'] !== ''
            ? $meta['filename']
            : 'upload';
        $clientMime = is_string($meta['mime'] ?? null) && trim($meta['mime']) !== ''
            ? strtolower(trim($meta['mime']))
            : null;
        $createdAt = CarbonImmutable::now('UTC');
        $expiresAt = $createdAt->addHours($this->defaultPruneAfterHours());

        $dimensions = $this->extractImageDimensions($tempDisk, $targetPath, $detectedMime);
        $metaPayload = ($dimensions[0] !== null || $dimensions[1] !== null)
            ? ['width' => $dimensions[0], 'height' => $dimensions[1]]
            : null;

        $sidecar = [
            'token' => $token,
            'disk' => $tempDisk,
            'ownerKey' => $ownerKey,
            'tenantId' => $session->tenant_id,
            'formId' => $session->form_key,
            'fieldPath' => $session->field_path,
            'originalName' => $originalName,
            'mime' => $detectedMime,
            'size' => $completed->size,
            'width' => $dimensions[0],
            'height' => $dimensions[1],
            'storedPath' => $targetPath,
            'checksumSha256' => $computedSha256,
            'createdAt' => $createdAt->format(DATE_ATOM),
        ];

        $storage = Storage::disk($tempDisk);
        try {
            $storage->put($sidecarPath, json_encode($sidecar, JSON_THROW_ON_ERROR));
        } catch (Throwable $exception) {
            $this->safeDelete($tempDisk, $targetPath);
            if (! $alreadyClaimed) {
                $this->markFailed($session, 'move_failed');
            }

            throw $exception;
        }

        $scanSettings = $this->scanCoordinator?->resolveSettings($scanConfig, $scanOverrides);
        $scanningEnabled = $scanSettings !== null
            ? $scanSettings['enabled']
            : (bool) $this->readConfig('form-builder.file_scanning.enabled', false);

        try {
            $record = $this->createLedgerRecord(
                session: $session,
                token: $token,
                ownerKey: $ownerKey,
                tempDisk: $tempDisk,
                targetPath: $targetPath,
                originalName: $originalName,
                clientMime: $clientMime,
                detectedMime: $detectedMime,
                extension: $extension !== '' ? $extension : null,
                size: $completed->size,
                sha256: $computedSha256,
                scanStatus: $scanningEnabled ? 'pending' : ScanStatus::Skipped->value,
                metaPayload: $metaPayload,
                expiresAt: $expiresAt,
            );
        } catch (Throwable $exception) {
            $this->safeDelete($tempDisk, $targetPath);
            $this->safeDelete($tempDisk, $sidecarPath);
            if (! $alreadyClaimed) {
                $this->markFailed($session, 'ledger_write_failed');
            }

            throw $exception;
        }

        // Remove tus staging object only after target copy + ledger row succeed (handles are already closed).
        if ($completed->disk !== $tempDisk || $completed->path !== $targetPath) {
            $this->cleanupObject($completed, $session);
        }

        $session->newQuery()
            ->where('id', $session->id)
            ->toBase()
            ->update([
                'status' => UploadSessionStatus::Completed->value,
                'temp_upload_id' => $record->id,
                'error' => null,
                'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ]);

        $session->status = UploadSessionStatus::Completed;
        $session->temp_upload_id = $record->id;
        $session->error = null;

        if ($scanningEnabled && $this->scanCoordinator !== null) {
            $record = $this->scanCoordinator->handleUploaded($record, $scanConfig, $scanOverrides);
        }

        $this->dispatchEvent(new ResumableUploadCompleted(
            sessionId: $session->id,
            protocol: $session->protocol,
            size: $completed->size,
            formKey: $session->form_key,
            fieldPath: $session->field_path,
            tenantId: $session->tenant_id,
            tempUploadId: $record->id,
        ));

        return $record;
    }

    public function syncMaxBytes(): int
    {
        $raw = $this->readConfig('form-builder.resumable_uploads.finalize_sync_max_bytes', self::DEFAULT_SYNC_MAX_BYTES);

        return is_int($raw) && $raw > 0
            ? $raw
            : (is_numeric($raw) && (int) $raw > 0 ? (int) $raw : self::DEFAULT_SYNC_MAX_BYTES);
    }

    private function claimCompleting(FormUploadSession $session, bool $alreadyClaimed = false): void
    {
        if ($alreadyClaimed && $session->status === UploadSessionStatus::Completing) {
            return;
        }

        $affected = $session->newQuery()
            ->where('id', $session->id)
            ->where('status', UploadSessionStatus::Active->value)
            ->toBase()
            ->update([
                'status' => UploadSessionStatus::Completing->value,
                'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ]);

        if ($affected !== 1) {
            throw ResumableUploadException::sessionNotActive($session->id, $session->status->value);
        }

        $session->status = UploadSessionStatus::Completing;
    }

    /**
     * Combine 4 KiB MIME sniffing, full-file SHA-256 hashing, and temp transfer into a single read pass.
     *
     * @param  list<string>  $acceptedTypes
     * @return array{sha256: string, mime: string, extension: string, targetPath: string}
     */
    private function inspectAndTransferObject(
        FormUploadSession $session,
        CompletedObject $completed,
        array $acceptedTypes,
        ?string $expectedSha256,
        string $tempDisk,
        string $tempDir,
        string $uuid,
        bool $alreadyClaimed,
    ): array {
        $sniffLimit = $this->mimeSniffBytes();
        $stream = $this->openReadStream($session, $completed);

        if (! is_resource($stream)) {
            if (! $alreadyClaimed) {
                $this->markFailed($session, 'read_failed');
            }

            throw new \RuntimeException('Unable to open finalized upload stream for verification.');
        }

        $hashContext = hash_init('sha256');
        $initialBuffer = '';
        $bytesRead = 0;
        $spoolPath = null;
        $targetPath = null;
        $isLocalTemp = $this->isLocalDisk($tempDisk);

        try {
            while (strlen($initialBuffer) < $sniffLimit && ! feof($stream)) {
                $chunk = fread($stream, self::STREAM_CHUNK_BYTES);
                if ($chunk === false) {
                    throw new \RuntimeException('Failed to read finalized upload stream.');
                }

                if ($chunk === '') {
                    if (feof($stream)) {
                        break;
                    }

                    continue;
                }

                $initialBuffer .= $chunk;
                $bytesRead += strlen($chunk);
                hash_update($hashContext, $chunk);
            }

            $headerBytes = substr($initialBuffer, 0, $sniffLimit);
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detected = $headerBytes !== '' ? $finfo->buffer($headerBytes) : 'application/octet-stream';
            $mime = is_string($detected) && trim($detected) !== '' ? strtolower(trim($detected)) : 'application/octet-stream';

            if ($acceptedTypes !== [] && ! $this->matchesAcceptedTypes($mime, $acceptedTypes)) {
                if (is_resource($stream)) {
                    fclose($stream);
                }

                $this->cleanupObject($completed, $session);
                $this->markFailed($session, 'upload_mime_not_allowed');

                throw ResumableUploadException::mimeNotAllowed(
                    'The uploaded file type is not allowed for this field.',
                    statusCode: 422,
                    sessionId: $session->id,
                    detectedMime: $mime,
                );
            }

            $extension = $this->resolveSafeExtension($mime);
            $targetPath = $this->normalizePath($tempDir.'/'.$uuid.($extension !== '' ? '.'.$extension : ''));

            if ($isLocalTemp) {
                $writePath = Storage::disk($tempDisk)->path($targetPath);
                $parentDir = dirname($writePath);
                if (! is_dir($parentDir) && ! @mkdir($parentDir, 0755, true) && ! is_dir($parentDir)) {
                    throw new \RuntimeException('Unable to create temporary upload directory.');
                }
            } else {
                $allocated = tempnam(sys_get_temp_dir(), 'fbfin_');
                if ($allocated === false) {
                    throw new \RuntimeException('Unable to allocate temporary staging file.');
                }
                $spoolPath = $allocated;
                $writePath = $spoolPath;
            }

            $destHandle = @fopen($writePath, 'wb');
            if ($destHandle === false) {
                throw new \RuntimeException('Unable to open temporary destination for finalized upload.');
            }

            try {
                if ($initialBuffer !== '') {
                    $this->writeAll($destHandle, $initialBuffer);
                    $initialBuffer = '';
                }

                while (! feof($stream)) {
                    $chunk = fread($stream, self::STREAM_CHUNK_BYTES);
                    if ($chunk === false) {
                        throw new \RuntimeException('Failed to read finalized upload stream.');
                    }

                    if ($chunk === '') {
                        if (feof($stream)) {
                            break;
                        }

                        continue;
                    }

                    $bytesRead += strlen($chunk);
                    hash_update($hashContext, $chunk);
                    $this->writeAll($destHandle, $chunk);
                }

                fflush($destHandle);
            } finally {
                if (is_resource($destHandle)) {
                    fclose($destHandle);
                }
            }
        } catch (ResumableUploadException $exception) {
            if ($isLocalTemp && $targetPath !== null) {
                $this->safeDelete($tempDisk, $targetPath);
            }
            if ($spoolPath !== null && is_file($spoolPath)) {
                @unlink($spoolPath);
            }

            throw $exception;
        } catch (Throwable $exception) {
            if ($isLocalTemp && $targetPath !== null) {
                $this->safeDelete($tempDisk, $targetPath);
            }
            if ($spoolPath !== null && is_file($spoolPath)) {
                @unlink($spoolPath);
            }
            if (! $alreadyClaimed) {
                $this->markFailed($session, 'move_failed');
            }

            throw $exception;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $computedSha256 = strtolower(hash_final($hashContext));

        if ($bytesRead !== $completed->size) {
            if ($isLocalTemp) {
                $this->safeDelete($tempDisk, $targetPath);
            }
            if ($spoolPath !== null && is_file($spoolPath)) {
                @unlink($spoolPath);
            }
            $this->cleanupObject($completed, $session);
            $this->markFailed($session, 'size_mismatch');

            throw ResumableUploadException::checksumMismatch(
                'Finalized object size does not match declared upload length.',
                statusCode: 409,
                sessionId: $session->id,
            );
        }

        if ($expectedSha256 !== null && trim($expectedSha256) !== '') {
            $normalizedExpected = strtolower(trim($expectedSha256));
            if (! hash_equals($normalizedExpected, $computedSha256)) {
                if ($isLocalTemp) {
                    $this->safeDelete($tempDisk, $targetPath);
                }
                if ($spoolPath !== null && is_file($spoolPath)) {
                    @unlink($spoolPath);
                }
                $this->cleanupObject($completed, $session);
                $this->markFailed($session, 'checksum_mismatch');

                throw ResumableUploadException::checksumMismatch(
                    'Full-file SHA-256 digest does not match declared sha256.',
                    statusCode: 409,
                    sessionId: $session->id,
                );
            }
        }

        if ($spoolPath !== null) {
            try {
                $uploadHandle = @fopen($spoolPath, 'rb');
                if ($uploadHandle === false) {
                    if (! $alreadyClaimed) {
                        $this->markFailed($session, 'move_failed');
                    }

                    throw new \RuntimeException('Unable to open temporary staging file for upload.');
                }

                try {
                    $written = Storage::disk($tempDisk)->writeStream($targetPath, $uploadHandle);
                } finally {
                    if (is_resource($uploadHandle)) {
                        fclose($uploadHandle);
                    }
                }

                if (! $written) {
                    if (! $alreadyClaimed) {
                        $this->markFailed($session, 'move_failed');
                    }

                    throw new \RuntimeException('Failed to write finalized upload to temp disk.');
                }
            } finally {
                if (is_file($spoolPath)) {
                    @unlink($spoolPath);
                }
            }
        }

        return [
            'sha256' => $computedSha256,
            'mime' => $mime,
            'extension' => $extension,
            'targetPath' => $targetPath,
        ];
    }

    /**
     * @param  resource  $handle
     */
    private function writeAll(mixed $handle, string $data): void
    {
        $length = strlen($data);
        $offset = 0;

        while ($offset < $length) {
            $written = fwrite($handle, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new \RuntimeException('Failed to write finalized upload bytes.');
            }

            $offset += $written;
        }
    }

    private function isLocalDisk(string $disk): bool
    {
        $driver = $this->readConfig("filesystems.disks.{$disk}.driver", 'local');

        return is_string($driver) && strtolower(trim($driver)) === 'local';
    }

    /**
     * @param  array<string, mixed>|null  $scanOverrides
     * @return array<string, mixed>
     */
    private function mergeScanOverrides(?FileScanningConfig $scanConfig, ?array $scanOverrides): array
    {
        $merged = $scanConfig !== null ? $scanConfig->toOverrides() : [];

        if ($scanOverrides !== null) {
            foreach ($scanOverrides as $key => $value) {
                if ($value !== null) {
                    $merged[$key] = $value;
                }
            }
        }

        return $merged;
    }

    private function revertToActive(FormUploadSession $session): void
    {
        $session->newQuery()
            ->where('id', $session->id)
            ->where('status', UploadSessionStatus::Completing->value)
            ->toBase()
            ->update([
                'status' => UploadSessionStatus::Active->value,
                'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ]);

        $session->status = UploadSessionStatus::Active;
    }

    /**
     * @return resource|null
     */
    private function openReadStream(FormUploadSession $session, CompletedObject $completed): mixed
    {
        if ($session->protocol === S3MultipartUploadDriver::PROTOCOL) {
            $driver = $this->manager->driver(S3MultipartUploadDriver::PROTOCOL);
            if ($driver instanceof S3MultipartUploadDriver) {
                $bucket = $driver->resolveSessionBucket($session);

                return $driver->resolveClient($completed->disk)->readObjectStream($bucket, $completed->path);
            }
        }

        return Storage::disk($completed->disk)->readStream($completed->path);
    }

    private function cleanupObject(CompletedObject $completed, FormUploadSession $session): void
    {
        try {
            if ($session->protocol === S3MultipartUploadDriver::PROTOCOL) {
                $driver = $this->manager->driver(S3MultipartUploadDriver::PROTOCOL);
                if ($driver instanceof S3MultipartUploadDriver) {
                    $bucket = $driver->resolveSessionBucket($session);
                    $driver->resolveClient($completed->disk)->deleteObject($bucket, $completed->path);

                    return;
                }
            }
        } catch (Throwable) {
            // Fall through to Storage::delete().
        }

        $this->safeDelete($completed->disk, $completed->path);
    }

    /**
     * @param  array<string, mixed>|null  $metaPayload
     */
    private function createLedgerRecord(
        FormUploadSession $session,
        string $token,
        ?string $ownerKey,
        string $tempDisk,
        string $targetPath,
        string $originalName,
        ?string $clientMime,
        string $detectedMime,
        ?string $extension,
        int $size,
        string $sha256,
        string $scanStatus,
        ?array $metaPayload,
        CarbonImmutable $expiresAt,
    ): TempUpload {
        if ($ownerKey !== null && trim($ownerKey) !== '') {
            return $this->ledger->create(new TempUploadData(
                token: $token,
                formKey: $session->form_key,
                fieldPath: $session->field_path,
                ownerKey: $ownerKey,
                disk: $tempDisk,
                path: $targetPath,
                originalName: $originalName,
                size: $size,
                expiresAt: $expiresAt,
                tenantId: $session->tenant_id,
                status: TempUploadStatus::Uploaded,
                transport: $session->protocol,
                uploadSessionId: $session->id,
                clientMime: $clientMime,
                detectedMime: substr($detectedMime, 0, 255),
                extension: $extension !== null ? substr($extension, 0, 16) : null,
                checksumSha256: $sha256,
                scanStatus: $scanStatus,
                meta: $metaPayload,
            ));
        }

        // Async queued finalization has owner_key_hash only (no raw ownerKey persisted in session metadata).
        $model = new TempUpload;
        if ($this->ledger instanceof TempUploadLedger) {
            $model->setTable($this->ledger->tableName());
        }

        $model->tenant_id = $session->tenant_id;
        $model->token_hash = hash('sha256', $token);
        $model->form_key = $session->form_key;
        $model->field_path = $session->field_path;
        $model->owner_key_hash = $session->owner_key_hash;
        $model->status = TempUploadStatus::Uploaded;
        $model->transport = $session->protocol;
        $model->upload_session_id = $session->id;
        $model->disk = $tempDisk;
        $model->path = $targetPath;
        $model->original_name = $originalName;
        $model->client_mime = $clientMime;
        $model->detected_mime = substr($detectedMime, 0, 255);
        $model->extension = $extension !== null ? substr($extension, 0, 16) : null;
        $model->size = $size;
        $model->checksum_sha256 = $sha256;
        $model->variant = 'original';
        $model->scan_status = $scanStatus;
        $model->scan_attempts = 0;
        $model->meta = $metaPayload;
        $model->expires_at = $expiresAt;
        $model->save();

        $this->dispatchEvent(TempUploadReceived::fromUpload($model));

        return $model;
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function extractImageDimensions(string $disk, string $path, string $mime): array
    {
        if (! str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
            return [null, null];
        }

        $diskDriver = $this->readConfig("filesystems.disks.{$disk}.driver", 'local');
        if (is_string($diskDriver) && strtolower(trim($diskDriver)) === 'local') {
            $absolutePath = Storage::disk($disk)->path($path);
            if (is_file($absolutePath)) {
                $info = @getimagesize($absolutePath);
                if (is_array($info)) {
                    return [$info[0] > 0 ? $info[0] : null, $info[1] > 0 ? $info[1] : null];
                }
            }
        }

        return [null, null];
    }

    private function markFailed(FormUploadSession $session, string $errorCode): void
    {
        $session->newQuery()
            ->where('id', $session->id)
            ->whereIn('status', [UploadSessionStatus::Active->value, UploadSessionStatus::Completing->value])
            ->toBase()
            ->update([
                'status' => UploadSessionStatus::Failed->value,
                'error' => substr($errorCode, 0, 255),
                'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ]);

        $session->status = UploadSessionStatus::Failed;
        $session->error = substr($errorCode, 0, 255);
    }

    /**
     * @param  list<string>  $acceptedTypes
     */
    private function matchesAcceptedTypes(string $mime, array $acceptedTypes): bool
    {
        $normalizedMime = strtolower(trim($mime));
        $derivedExt = self::MIME_EXTENSION_MAP[$normalizedMime] ?? '';

        foreach ($acceptedTypes as $rawRule) {
            $rule = strtolower(trim($rawRule));
            if ($rule === '' || $rule === '*/*' || $rule === '*') {
                return true;
            }

            if (str_ends_with($rule, '/*')) {
                if (str_starts_with($normalizedMime, substr($rule, 0, -1))) {
                    return true;
                }

                continue;
            }

            if (str_starts_with($rule, '.')) {
                if ($derivedExt !== '' && ltrim($rule, '.') === $derivedExt) {
                    return true;
                }

                continue;
            }

            if (str_contains($rule, '/') && $normalizedMime === $rule) {
                return true;
            }

            if (! str_contains($rule, '/') && $derivedExt !== '' && $rule === $derivedExt) {
                return true;
            }
        }

        return false;
    }

    private function resolveSafeExtension(string $detectedMime): string
    {
        return self::MIME_EXTENSION_MAP[strtolower(trim($detectedMime))] ?? '';
    }

    /**
     * @return list<string>
     */
    private function extractStringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $result[] = trim($entry);
            }
        }

        return $result;
    }

    private function safeDelete(string $disk, string $path): void
    {
        if ($disk === '' || $path === '') {
            return;
        }

        try {
            Storage::disk($disk)->delete($path);
        } catch (Throwable) {
            // Best-effort cleanup.
        }
    }

    private function mimeSniffBytes(): int
    {
        $raw = $this->readConfig('form-builder.uploads.mime_sniff_bytes', self::DEFAULT_MIME_SNIFF_BYTES);

        return is_int($raw) && $raw > 0
            ? $raw
            : (is_numeric($raw) && (int) $raw > 0 ? (int) $raw : self::DEFAULT_MIME_SNIFF_BYTES);
    }

    private function defaultTempDisk(): string
    {
        $raw = $this->readConfig('form-builder.uploads.temp_disk', 'local');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'local';
    }

    private function defaultTempDirectory(): string
    {
        $raw = $this->readConfig('form-builder.uploads.temp_directory', 'form-builder/tmp');
        $normalized = is_string($raw) ? trim(str_replace('\\', '/', $raw), '/') : '';

        return $normalized !== '' ? $normalized : 'form-builder/tmp';
    }

    private function defaultPruneAfterHours(): int
    {
        $raw = $this->readConfig('form-builder.uploads.prune_after_hours', self::DEFAULT_PRUNE_AFTER_HOURS);

        return is_int($raw) && $raw > 0
            ? $raw
            : (is_numeric($raw) && (int) $raw > 0 ? (int) $raw : self::DEFAULT_PRUNE_AFTER_HOURS);
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $collapsed = preg_replace('#/+#', '/', $normalized);

        return is_string($collapsed) ? $collapsed : $normalized;
    }

    private function readConfig(string $key, mixed $default): mixed
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        return $this->container->make('config')->get($key, $default);
    }

    private function dispatchJob(object $job): void
    {
        if ($this->container->bound(BusDispatcher::class)) {
            $this->container->make(BusDispatcher::class)->dispatch($job);

            return;
        }

        dispatch($job);
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $this->container->make('events')->dispatch($event);
    }
}
