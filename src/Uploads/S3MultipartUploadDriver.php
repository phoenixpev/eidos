<?php

declare(strict_types=1);

namespace Eidos\Forms\Uploads;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ResumableUploadDriverContract;
use Eidos\Forms\Contracts\S3MultipartClientContract;
use Eidos\Forms\Enums\UploadSessionStatus;
use Eidos\Forms\Events\ResumableUploadAborted;
use Eidos\Forms\Events\ResumableUploadStarted;
use Eidos\Forms\Exceptions\ResumableUploadException;
use Eidos\Forms\Models\FormUploadSession;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class S3MultipartUploadDriver implements ResumableUploadDriverContract
{
    public const string PROTOCOL = 's3_multipart';

    public const int MIB = 1_048_576;

    public const int MIN_PART_SIZE_BYTES = 5_242_880; // 5 MiB

    public const int MAX_OBJECT_SIZE_BYTES = 5_497_558_138_880; // 5 TiB

    public const int MAX_PARTS = 10_000;

    private const int DEFAULT_PART_SIZE_BYTES = 8_388_608; // 8 MiB

    private const int DEFAULT_PRESIGN_TTL_SECONDS = 900;

    private const int DEFAULT_MAX_PARTS_PER_PRESIGN = 100;

    private const int DEFAULT_SESSION_TTL_HOURS = 24;

    private const int DEFAULT_MAX_ACTIVE_SESSIONS = 5;

    private readonly Container $container;

    public function __construct(
        ?Container $container = null,
        private readonly ?S3MultipartClientContract $client = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function protocol(): string
    {
        return self::PROTOCOL;
    }

    /**
     * Compute the MiB-aligned part size: max(5 MiB, floor, ceil(uploadLength / 10000)), rounded up to next MiB.
     */
    public static function calculatePartSize(int $uploadLength, int $configuredFloorBytes = self::DEFAULT_PART_SIZE_BYTES): int
    {
        if ($uploadLength < 0) {
            throw new InvalidArgumentException('Upload length must be non-negative.');
        }

        $minPerPart = $uploadLength > 0 ? intdiv($uploadLength + self::MAX_PARTS - 1, self::MAX_PARTS) : 0;
        $rawFloor = max(self::MIN_PART_SIZE_BYTES, $configuredFloorBytes, $minPerPart);
        $mibCount = intdiv($rawFloor + self::MIB - 1, self::MIB);

        return $mibCount * self::MIB;
    }

    public static function calculatePartCount(int $uploadLength, int $partSize): int
    {
        if ($uploadLength <= 0) {
            return 0;
        }

        if ($partSize < self::MIN_PART_SIZE_BYTES) {
            throw new InvalidArgumentException('S3 multipart part size must be at least 5 MiB.');
        }

        return intdiv($uploadLength + $partSize - 1, $partSize);
    }

    public function begin(BeginUploadRequest $request): FormUploadSession
    {
        $maxSessions = $this->maxActiveSessionsPerOwner();
        if ($this->countActiveSessionsForOwner($request->ownerKeyHash, $request->tenantId) >= $maxSessions) {
            throw ResumableUploadException::sessionLimitExceeded($maxSessions);
        }

        if ($request->uploadLength <= 0) {
            throw ResumableUploadException::invalidRequest('Multipart upload size must be greater than zero.', 422);
        }

        $maxSize = self::MAX_OBJECT_SIZE_BYTES;
        if ($request->maxFileSizeBytes !== null && $request->maxFileSizeBytes > 0) {
            $maxSize = min($maxSize, $request->maxFileSizeBytes);
        }

        if ($request->uploadLength > $maxSize) {
            throw ResumableUploadException::payloadTooLarge(
                "Upload size exceeds maximum allowed size of {$maxSize} bytes.",
            );
        }

        if ($request->mime !== null && $request->mime !== '' && $request->acceptedTypes !== []) {
            if (! $this->matchesAcceptedMime($request->mime, $request->acceptedTypes)) {
                throw ResumableUploadException::mimeNotAllowed(
                    'The declared file type is not allowed for this field.',
                    statusCode: 415,
                    detectedMime: $request->mime,
                );
            }
        }

        if ($request->chunkSizeBytes !== null && $request->chunkSizeBytes < self::MIN_PART_SIZE_BYTES) {
            throw new InvalidArgumentException('S3 multipart chunkSize must be at least 5 MiB (5,242,880 bytes).');
        }

        $floor = $request->chunkSizeBytes ?? $this->configuredPartSize();
        $partSize = self::calculatePartSize($request->uploadLength, $floor);
        $partCount = self::calculatePartCount($request->uploadLength, $partSize);

        if ($partCount > self::MAX_PARTS) {
            throw ResumableUploadException::invalidRequest(
                'Upload exceeds the S3 limit of 10,000 multipart upload parts.',
                422,
            );
        }

        $disk = $this->tempDisk();
        $bucket = $this->bucketForDisk($disk);
        $client = $this->resolveClient($disk);

        $sessionId = (string) Str::ulid();
        $tenantScope = TenantContext::pathSegment($request->tenantId) ?? '_global';
        $key = $this->normalizePath($this->tempDirectory().'/'.$tenantScope.'/mpu/'.$sessionId);
        $checksumAlgorithm = $this->configuredChecksumAlgorithm();

        $created = $client->createMultipartUpload(
            bucket: $bucket,
            key: $key,
            contentType: $request->mime,
            checksumAlgorithm: $checksumAlgorithm,
        );

        $uploadId = $created['uploadId'];
        $ttlHours = $request->ttlHours > 0 ? $request->ttlHours : $this->sessionTtlHours();
        $expiresAt = CarbonImmutable::now('UTC')->addHours($ttlHours);

        $metadata = [
            'filename' => $this->sanitizeFilename($request->filename),
            'mime' => $request->mime,
            'lastModified' => $request->lastModified,
            'acceptedTypes' => $request->acceptedTypes,
            'maxFileSizeBytes' => $request->maxFileSizeBytes,
            'bucket' => $bucket,
        ];

        $session = new FormUploadSession;
        $session->id = $sessionId;
        $session->tenant_id = $request->tenantId;
        $session->protocol = self::PROTOCOL;
        $session->form_key = $request->formKey;
        $session->field_path = $request->fieldPath;
        $session->owner_key_hash = $request->ownerKeyHash;
        $session->context_idempotency_hash = $request->contextIdempotencyHash;
        $session->status = UploadSessionStatus::Active;
        $session->disk = $disk;
        $session->path = $key;
        $session->upload_length = $request->uploadLength;
        $session->upload_offset = 0;
        $session->part_size = $partSize;
        $session->part_count = $partCount;
        $session->s3_upload_id = $uploadId;
        $session->checksum_algorithm = $checksumAlgorithm;
        $session->client_sha256 = $request->clientSha256;
        $session->metadata = $metadata;
        $session->expires_at = $expiresAt;

        try {
            $session->save();
        } catch (Throwable $exception) {
            try {
                $client->abortMultipartUpload($bucket, $key, $uploadId);
            } catch (Throwable) {
                // Best-effort abort so no orphaned MPU remains after DB failure.
            }

            throw $exception;
        }

        $this->dispatchEvent(new ResumableUploadStarted(
            sessionId: $session->id,
            protocol: self::PROTOCOL,
            size: $session->upload_length,
            formKey: $session->form_key,
            fieldPath: $session->field_path,
            tenantId: $session->tenant_id,
        ));

        return $session;
    }

    /**
     * Presign PUT URLs for a batch of multipart upload parts.
     *
     * @param  list<array{partNumber: int, checksum?: ?string}>  $parts
     * @return list<array{partNumber: int, url: string, method: 'PUT', headers: array<string, string>, expiresAt: string}>
     */
    public function presignParts(FormUploadSession $session, array $parts): array
    {
        if ($session->expires_at->isPast()) {
            throw ResumableUploadException::expired($session->id);
        }

        if ($session->status !== UploadSessionStatus::Active) {
            throw ResumableUploadException::sessionNotActive($session->id, $session->status->value);
        }

        $maxPartsPerRequest = $this->maxPartsPerPresignRequest();
        if (count($parts) === 0 || count($parts) > $maxPartsPerRequest) {
            throw ResumableUploadException::invalidRequest(
                "Between 1 and {$maxPartsPerRequest} parts may be presigned per request.",
                422,
                sessionId: $session->id,
            );
        }

        $partSize = $session->part_size ?? 0;
        $partCount = $session->part_count ?? 0;
        $uploadId = $session->s3_upload_id;

        if ($partSize < self::MIN_PART_SIZE_BYTES || $partCount < 1 || $uploadId === null || $uploadId === '') {
            throw ResumableUploadException::sessionNotActive($session->id, $session->status->value);
        }

        $bucket = $this->resolveSessionBucket($session);
        $client = $this->resolveClient($session->disk);
        $ttl = $this->presignTtlSeconds();
        $checksumAlgorithm = $session->checksum_algorithm;

        /** @var list<array{partNumber: int, url: string, method: 'PUT', headers: array<string, string>, expiresAt: string}> $signed */
        $signed = [];

        foreach ($parts as $item) {
            $partNumber = $item['partNumber'];
            if ($partNumber < 1 || $partNumber > $partCount) {
                throw ResumableUploadException::invalidRequest(
                    "Part number [{$partNumber}] is out of range (1..{$partCount}).",
                    422,
                    sessionId: $session->id,
                );
            }

            $checksumValue = $item['checksum'] ?? null;
            if ($checksumAlgorithm !== null && $checksumAlgorithm !== '') {
                if (! is_string($checksumValue) || trim($checksumValue) === '') {
                    throw ResumableUploadException::invalidRequest(
                        "Checksum ({$checksumAlgorithm}) is required for part {$partNumber}.",
                        422,
                        sessionId: $session->id,
                    );
                }
            }

            $contentLength = $this->expectedPartLength($session->upload_length, $partSize, $partCount, $partNumber);

            $presigned = $client->presignUploadPart(
                bucket: $bucket,
                key: $session->path,
                uploadId: $uploadId,
                partNumber: $partNumber,
                contentLength: $contentLength,
                ttlSeconds: $ttl,
                checksumAlgorithm: $checksumAlgorithm,
                checksumValue: is_string($checksumValue) ? trim($checksumValue) : null,
            );

            $signed[] = [
                'partNumber' => $partNumber,
                'url' => $presigned['url'],
                'method' => 'PUT',
                'headers' => $presigned['headers'],
                'expiresAt' => $presigned['expiresAt'],
            ];
        }

        return $signed;
    }

    public function status(FormUploadSession $session): UploadProgress
    {
        $uploadId = $session->s3_upload_id;
        $uploaded = [];

        if ($uploadId !== null && $uploadId !== '' && ! $session->status->isTerminal()) {
            $bucket = $this->resolveSessionBucket($session);
            $uploaded = $this->resolveClient($session->disk)->listParts($bucket, $session->path, $uploadId);
        }

        $uploadedBytes = 0;
        foreach ($uploaded as $part) {
            $uploadedBytes += $part['size'];
        }

        return new UploadProgress(
            sessionId: $session->id,
            protocol: self::PROTOCOL,
            status: $session->status,
            uploadLength: $session->upload_length,
            uploadOffset: $uploadedBytes,
            partSize: $session->part_size,
            partCount: $session->part_count,
            uploadedParts: $uploaded,
            expiresAt: $session->expires_at,
        );
    }

    public function complete(FormUploadSession $session, CompleteUploadRequest $request): CompletedObject
    {
        // Atomic CAS: strictly transition active -> completing once.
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

        return $this->completeAlreadyClaimed($session, $request);
    }

    /**
     * Finish multipart completion when the caller already won the atomic `active -> completing` CAS.
     */
    public function completeAlreadyClaimed(FormUploadSession $session, CompleteUploadRequest $request): CompletedObject
    {
        $partSize = $session->part_size ?? 0;
        $partCount = $session->part_count ?? 0;
        $uploadId = $session->s3_upload_id;

        if ($partSize < self::MIN_PART_SIZE_BYTES || $partCount < 1 || $uploadId === null || $uploadId === '') {
            $this->markFailed($session, 'session_corrupt');

            throw ResumableUploadException::sessionNotActive($session->id, $session->status->value);
        }

        $bucket = $this->resolveSessionBucket($session);
        $client = $this->resolveClient($session->disk);

        try {
            $metadata = is_array($session->metadata) ? $session->metadata : [];
            if (($metadata['s3_completed'] ?? false) === true) {
                return $this->verifyCompletedHead($session, $client, $bucket, null);
            }

            try {
                $remoteParts = $client->listParts($bucket, $session->path, $uploadId);
            } catch (Throwable $listException) {
                if ($this->isNoSuchUploadException($listException)) {
                    $head = $client->headObject($bucket, $session->path);
                    if ($head !== null) {
                        $this->markS3Completed($session);

                        return $this->assertCompletedHeadSize($session, $head, null);
                    }
                }

                throw $listException;
            }

            /** @var array<int, array{partNumber: int, size: int, etag: string}> $byNumber */
            $byNumber = [];
            foreach ($remoteParts as $part) {
                $byNumber[$part['partNumber']] = $part;
            }

            /** @var list<int> $missing */
            $missing = [];
            for ($number = 1; $number <= $partCount; $number++) {
                if (! isset($byNumber[$number])) {
                    $missing[] = $number;
                }
            }

            if ($missing !== []) {
                $this->revertToActive($session);

                throw ResumableUploadException::partsMissing($missing, $session->id);
            }

            $totalBytes = 0;
            /** @var list<array{partNumber: int, etag: string}> $canonicalParts */
            $canonicalParts = [];

            for ($number = 1; $number <= $partCount; $number++) {
                $remote = $byNumber[$number];
                $expectedLength = $this->expectedPartLength($session->upload_length, $partSize, $partCount, $number);

                if ($remote['size'] !== $expectedLength) {
                    $this->revertToActive($session);

                    throw ResumableUploadException::partSizeInvalid(
                        "Part {$number} has size {$remote['size']} bytes; expected {$expectedLength} bytes.",
                        $session->id,
                        $number,
                    );
                }

                $totalBytes += $remote['size'];
                $canonicalParts[] = [
                    'partNumber' => $number,
                    'etag' => $remote['etag'],
                ];
            }

            if ($totalBytes !== $session->upload_length) {
                $this->revertToActive($session);

                throw ResumableUploadException::partSizeInvalid(
                    'Total size of uploaded parts does not match declared upload length.',
                    $session->id,
                );
            }

            if ($request->parts !== []) {
                $this->verifyClientEtags($session, $byNumber, $request->parts, $partCount);
            }

            $completed = $client->completeMultipartUpload($bucket, $session->path, $uploadId, $canonicalParts);
            $this->markS3Completed($session);

            return $this->verifyCompletedHead($session, $client, $bucket, $completed['etag']);
        } catch (ResumableUploadException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Do not mark terminal failure here so queued FinalizeResumableUploadJob retries ($tries = 3) can succeed.
            throw new RuntimeException('Failed to complete S3 multipart upload.', previous: $exception);
        }
    }

    public function abort(FormUploadSession $session): void
    {
        $uploadId = $session->s3_upload_id;
        if ($uploadId !== null && $uploadId !== '') {
            $bucket = $this->resolveSessionBucket($session);
            $this->resolveClient($session->disk)->abortMultipartUpload($bucket, $session->path, $uploadId);
        }

        if (! $session->status->isTerminal()) {
            $session->status = UploadSessionStatus::Aborted;
            $session->save();

            $this->dispatchEvent(new ResumableUploadAborted(
                sessionId: $session->id,
                protocol: self::PROTOCOL,
                size: $session->upload_length,
                formKey: $session->form_key,
                fieldPath: $session->field_path,
                tenantId: $session->tenant_id,
            ));
        }
    }

    public function resolveSessionBucket(FormUploadSession $session): string
    {
        $metadata = is_array($session->metadata) ? $session->metadata : [];
        $metaBucket = $metadata['bucket'] ?? null;
        if (is_string($metaBucket) && trim($metaBucket) !== '') {
            return trim($metaBucket);
        }

        return $this->bucketForDisk($session->disk);
    }

    public function resolveClient(string $disk): S3MultipartClientContract
    {
        if ($this->client !== null) {
            return $this->client;
        }

        if ($this->container->bound(S3MultipartClientContract::class)) {
            return $this->container->make(S3MultipartClientContract::class);
        }

        return AwsS3MultipartClientAdapter::fromDisk($disk);
    }

    /**
     * @param  array<int, array{partNumber: int, size: int, etag: string}>  $remoteByNumber
     * @param  list<array{partNumber: int, etag: string}>  $clientParts
     */
    private function verifyClientEtags(
        FormUploadSession $session,
        array $remoteByNumber,
        array $clientParts,
        int $partCount,
    ): void {
        /** @var array<int, string> $clientByNumber */
        $clientByNumber = [];
        foreach ($clientParts as $part) {
            $number = $part['partNumber'];
            if ($number < 1 || $number > $partCount) {
                $this->revertToActive($session);

                throw ResumableUploadException::partSizeInvalid("Invalid part number [{$number}].", $session->id, $number);
            }

            $clientByNumber[$number] = $this->normalizeEtag($part['etag']);
        }

        /** @var list<int> $missing */
        $missing = [];
        for ($number = 1; $number <= $partCount; $number++) {
            if (! isset($clientByNumber[$number])) {
                $missing[] = $number;
            }
        }

        if ($missing !== []) {
            $this->revertToActive($session);

            throw ResumableUploadException::partsMissing($missing, $session->id);
        }

        for ($number = 1; $number <= $partCount; $number++) {
            $remoteEtag = $this->normalizeEtag($remoteByNumber[$number]['etag']);
            if (! hash_equals($remoteEtag, $clientByNumber[$number])) {
                $this->revertToActive($session);

                throw ResumableUploadException::checksumMismatch(
                    "ETag mismatch for part {$number}.",
                    statusCode: 409,
                    sessionId: $session->id,
                );
            }
        }
    }

    private function verifyCompletedHead(
        FormUploadSession $session,
        S3MultipartClientContract $client,
        string $bucket,
        ?string $completedEtag,
    ): CompletedObject {
        $head = $client->headObject($bucket, $session->path);

        return $this->assertCompletedHeadSize($session, $head, $completedEtag);
    }

    /**
     * @param  array{size: int, etag: ?string, contentType: ?string}|null  $head
     */
    private function assertCompletedHeadSize(
        FormUploadSession $session,
        ?array $head,
        ?string $completedEtag,
    ): CompletedObject {
        if ($head === null || $head['size'] !== $session->upload_length) {
            $this->markFailed($session, 'head_size_mismatch');

            throw ResumableUploadException::checksumMismatch(
                'Completed S3 object size does not match declared upload length.',
                statusCode: 409,
                sessionId: $session->id,
            );
        }

        return new CompletedObject(
            disk: $session->disk,
            path: $session->path,
            size: $head['size'],
            etag: $completedEtag ?? $head['etag'],
        );
    }

    private function markS3Completed(FormUploadSession $session): void
    {
        $metadata = is_array($session->metadata) ? $session->metadata : [];
        if (($metadata['s3_completed'] ?? false) === true) {
            return;
        }

        $metadata['s3_completed'] = true;
        $session->metadata = $metadata;
        $session->save();
    }

    private function isNoSuchUploadException(Throwable $exception): bool
    {
        if (method_exists($exception, 'getAwsErrorCode')) {
            $code = $exception->getAwsErrorCode();
            if (is_string($code) && strcasecmp($code, 'NoSuchUpload') === 0) {
                return true;
            }
        }

        return stripos($exception->getMessage(), 'NoSuchUpload') !== false;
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

    private function expectedPartLength(int $uploadLength, int $partSize, int $partCount, int $partNumber): int
    {
        if ($partNumber < $partCount) {
            return $partSize;
        }

        return $uploadLength - ($partSize * ($partCount - 1));
    }

    private function normalizeEtag(string $etag): string
    {
        return strtolower(trim(trim($etag), '"'));
    }

    private function countActiveSessionsForOwner(string $ownerKeyHash, ?string $tenantId): int
    {
        $query = FormUploadSession::query()
            ->where('owner_key_hash', $ownerKeyHash)
            ->whereIn('status', [UploadSessionStatus::Active->value, UploadSessionStatus::Completing->value])
            ->where('expires_at', '>', CarbonImmutable::now('UTC')->toDateTimeString());

        if ($tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $tenantId);
        }

        return $query->count();
    }

    private function configuredPartSize(): int
    {
        return max(
            self::MIN_PART_SIZE_BYTES,
            $this->positiveInt(
                $this->readConfig('form-builder.resumable_uploads.s3_multipart.part_size', self::DEFAULT_PART_SIZE_BYTES),
                self::DEFAULT_PART_SIZE_BYTES,
            ),
        );
    }

    private function configuredChecksumAlgorithm(): ?string
    {
        $raw = $this->readConfig('form-builder.resumable_uploads.s3_multipart.checksum_algorithm', 'SHA256');
        if ($raw === null || ! is_string($raw)) {
            return null;
        }

        $normalized = strtoupper(trim($raw));

        return in_array($normalized, ['SHA256', 'CRC32', 'CRC32C', 'CRC64NVME'], true) ? $normalized : null;
    }

    private function presignTtlSeconds(): int
    {
        return $this->positiveInt(
            $this->readConfig('form-builder.resumable_uploads.s3_multipart.presign_ttl_seconds', self::DEFAULT_PRESIGN_TTL_SECONDS),
            self::DEFAULT_PRESIGN_TTL_SECONDS,
        );
    }

    private function maxPartsPerPresignRequest(): int
    {
        return $this->positiveInt(
            $this->readConfig('form-builder.resumable_uploads.s3_multipart.max_parts_per_presign_request', self::DEFAULT_MAX_PARTS_PER_PRESIGN),
            self::DEFAULT_MAX_PARTS_PER_PRESIGN,
        );
    }

    private function sessionTtlHours(): int
    {
        return $this->positiveInt(
            $this->readConfig('form-builder.resumable_uploads.session_ttl_hours', self::DEFAULT_SESSION_TTL_HOURS),
            self::DEFAULT_SESSION_TTL_HOURS,
        );
    }

    private function maxActiveSessionsPerOwner(): int
    {
        return $this->positiveInt(
            $this->readConfig('form-builder.resumable_uploads.max_active_sessions_per_owner', self::DEFAULT_MAX_ACTIVE_SESSIONS),
            self::DEFAULT_MAX_ACTIVE_SESSIONS,
        );
    }

    private function tempDisk(): string
    {
        $raw = $this->readConfig('form-builder.uploads.temp_disk', 'local');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'local';
    }

    private function tempDirectory(): string
    {
        $raw = $this->readConfig('form-builder.uploads.temp_directory', 'form-builder/tmp');
        $normalized = is_string($raw) ? trim(str_replace('\\', '/', $raw), '/') : '';

        return $normalized !== '' ? $normalized : 'form-builder/tmp';
    }

    private function bucketForDisk(string $disk): string
    {
        $bucket = $this->readConfig("filesystems.disks.{$disk}.bucket", '');
        if (is_string($bucket) && trim($bucket) !== '') {
            return trim($bucket);
        }

        return 'default';
    }

    /**
     * @param  list<string>  $acceptedTypes
     */
    private function matchesAcceptedMime(string $mime, array $acceptedTypes): bool
    {
        $normalizedMime = strtolower(trim($mime));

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

            if (str_contains($rule, '/') && $normalizedMime === $rule) {
                return true;
            }
        }

        return false;
    }

    private function sanitizeFilename(string $filename): string
    {
        $base = basename(str_replace('\\', '/', $filename));
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', $base) ?? 'upload';
        $trimmed = trim($cleaned);

        return $trimmed !== '' ? Str::substr($trimmed, 0, 255) : 'upload';
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $collapsed = preg_replace('#/+#', '/', $normalized);

        return is_string($collapsed) ? $collapsed : $normalized;
    }

    private function positiveInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }

    private function readConfig(string $key, mixed $default): mixed
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        return $this->container->make('config')->get($key, $default);
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $this->container->make('events')->dispatch($event);
    }
}
