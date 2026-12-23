<?php

declare(strict_types=1);

namespace Eidos\Forms\Uploads;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ResumableUploadDriverContract;
use Eidos\Forms\Enums\UploadSessionStatus;
use Eidos\Forms\Events\ResumableUploadAborted;
use Eidos\Forms\Events\ResumableUploadExpired;
use Eidos\Forms\Events\ResumableUploadStarted;
use Eidos\Forms\Exceptions\ResumableUploadException;
use Eidos\Forms\Models\FormUploadSession;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class TusUploadDriver implements ResumableUploadDriverContract
{
    public const string PROTOCOL = 'tus';

    public const string TUS_VERSION = '1.0.0';

    public const string TUS_EXTENSIONS = 'creation,creation-with-upload,checksum,termination,expiration';

    private const int STREAM_READ_BYTES = 65_536;

    private const int DEFAULT_CHUNK_SIZE = 8_388_608; // 8 MiB

    private const int DEFAULT_MAX_SIZE = 5_368_709_120; // 5 GiB

    private const int DEFAULT_SESSION_TTL_HOURS = 24;

    private const int DEFAULT_MAX_ACTIVE_SESSIONS = 5;

    private const int LOCK_SECONDS = 30;

    private const int LOCK_WAIT_SECONDS = 5;

    /** @var list<string> */
    private const array DEFAULT_CHECKSUM_ALGORITHMS = ['sha1', 'sha256', 'md5'];

    /** @var array<string, int> */
    private const array DIGEST_BYTE_LENGTHS = [
        'sha1' => 20,
        'sha256' => 32,
        'md5' => 16,
    ];

    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function protocol(): string
    {
        return self::PROTOCOL;
    }

    public function begin(BeginUploadRequest $request): FormUploadSession
    {
        $maxSessions = $this->maxActiveSessionsPerOwner();
        $activeCount = $this->countActiveSessionsForOwner($request->ownerKeyHash, $request->tenantId);
        if ($activeCount >= $maxSessions) {
            throw ResumableUploadException::sessionLimitExceeded($maxSessions);
        }

        $maxSize = $this->maxSizeBytes();
        if ($request->maxFileSizeBytes !== null && $request->maxFileSizeBytes > 0) {
            $maxSize = min($maxSize, $request->maxFileSizeBytes);
        }

        if ($request->uploadLength > $maxSize) {
            throw ResumableUploadException::payloadTooLarge(
                "Upload length exceeds maximum allowed size of {$maxSize} bytes.",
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

        $checksumAlgorithm = null;
        if ($request->checksumAlgorithm !== null && trim($request->checksumAlgorithm) !== '') {
            $candidate = strtolower(trim($request->checksumAlgorithm));
            if (! in_array($candidate, $this->supportedChecksumAlgorithms(), true)) {
                throw ResumableUploadException::invalidRequest("Unsupported checksum algorithm [{$candidate}].", 400);
            }

            $checksumAlgorithm = $candidate;
        }

        $stagingDisk = $this->stagingDisk();
        $this->assertLocalStagingDisk($stagingDisk);

        $sessionId = (string) Str::ulid();
        $tenantScope = TenantContext::pathSegment($request->tenantId) ?? '_global';
        $stagingDir = $this->stagingDirectory();
        $relativePath = $this->normalizePath($stagingDir.'/'.$tenantScope.'/'.$sessionId.'.part');

        $absolutePath = $this->resolveAbsolutePath($stagingDisk, $relativePath);
        $parentDir = dirname($absolutePath);
        if (! is_dir($parentDir) && ! @mkdir($parentDir, 0755, true) && ! is_dir($parentDir)) {
            throw new \RuntimeException('Unable to create tus staging directory.');
        }

        $handle = @fopen($absolutePath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Unable to initialize tus staging file.');
        }
        fclose($handle);

        $ttlHours = $request->ttlHours > 0 ? $request->ttlHours : $this->sessionTtlHours();
        $expiresAt = CarbonImmutable::now('UTC')->addHours($ttlHours);

        $metadata = [
            'filename' => $this->sanitizeFilename($request->filename),
            'mime' => $request->mime,
            'lastModified' => $request->lastModified,
            'acceptedTypes' => $request->acceptedTypes,
            'maxFileSizeBytes' => $request->maxFileSizeBytes,
            'chunkSizeBytes' => $request->chunkSizeBytes,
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
        $session->disk = $stagingDisk;
        $session->path = $relativePath;
        $session->upload_length = $request->uploadLength;
        $session->upload_offset = 0;
        $session->checksum_algorithm = $checksumAlgorithm;
        $session->client_sha256 = $request->clientSha256;
        $session->metadata = $metadata;
        $session->expires_at = $expiresAt;
        $session->save();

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
     * Stream and append a PATCH chunk (or creation-with-upload body) to the session staging file.
     *
     * Note: The caller owns and closes `$inputStream`. All package-opened temp and staging file handles
     * are strictly closed before any move, unlink, or finalization call for Windows flock() safety.
     */
    public function appendChunk(
        FormUploadSession $session,
        int $expectedOffset,
        mixed $inputStream,
        ?int $maxChunkBytes = null,
        ?string $uploadChecksumHeader = null,
    ): FormUploadSession {
        if (! is_resource($inputStream)) {
            throw ResumableUploadException::invalidRequest('Request body stream is unavailable.', 400, sessionId: $session->id);
        }

        $parsedChecksum = null;
        if ($uploadChecksumHeader !== null && trim($uploadChecksumHeader) !== '') {
            $parsedChecksum = $this->parseUploadChecksum($uploadChecksumHeader, $session->id);
        }

        $effectiveChunkLimit = $maxChunkBytes !== null && $maxChunkBytes > 0
            ? $maxChunkBytes
            : $this->chunkSizeBytes();

        $tempChunkPath = null;
        $chunkBytes = 0;
        $expiredToDispatch = null;
        $lock = Cache::lock("fb:tus:{$session->id}", self::LOCK_SECONDS);
        $lockAcquired = false;

        try {
            // Stream and checksum-verify into an isolated temp chunk file BEFORE acquiring the cache lock
            // so slow client network I/O never holds the lock, and checksum failures (460) leave staging untouched.
            if ($session->status === UploadSessionStatus::Active && ! $session->expires_at->isPast()) {
                $preLockLimit = ($expectedOffset === $session->upload_offset && $session->upload_length >= $session->upload_offset)
                    ? min($effectiveChunkLimit, $session->upload_length - $session->upload_offset)
                    : $effectiveChunkLimit;

                $tempChunkPath = $this->createTempChunkFile();
                $chunkWriteHandle = @fopen($tempChunkPath, 'wb');
                if ($chunkWriteHandle === false) {
                    throw new \RuntimeException('Unable to open temporary chunk staging file.');
                }

                $hashContext = $parsedChecksum !== null ? hash_init($parsedChecksum['algorithm']) : null;

                try {
                    while (! feof($inputStream)) {
                        $buffer = fread($inputStream, self::STREAM_READ_BYTES);
                        if ($buffer === false) {
                            throw ResumableUploadException::invalidRequest('Failed to read upload chunk stream.', 400, sessionId: $session->id);
                        }

                        if ($buffer === '') {
                            if (feof($inputStream)) {
                                break;
                            }

                            continue;
                        }

                        $readLength = strlen($buffer);
                        $chunkBytes += $readLength;

                        if ($chunkBytes > $effectiveChunkLimit) {
                            throw ResumableUploadException::payloadTooLarge(
                                "Upload chunk exceeds maximum chunk size of {$effectiveChunkLimit} bytes.",
                                $session->id,
                            );
                        }

                        if ($chunkBytes > $preLockLimit) {
                            throw ResumableUploadException::payloadTooLarge(
                                'Upload chunk would exceed declared Upload-Length.',
                                $session->id,
                            );
                        }

                        if ($hashContext !== null) {
                            hash_update($hashContext, $buffer);
                        }

                        $written = 0;
                        while ($written < $readLength) {
                            $bytesWritten = fwrite($chunkWriteHandle, substr($buffer, $written));
                            if ($bytesWritten === false || $bytesWritten === 0) {
                                throw new \RuntimeException('Failed to write upload chunk to temporary file.');
                            }
                            $written += $bytesWritten;
                        }
                    }

                    fflush($chunkWriteHandle);
                } finally {
                    if (is_resource($chunkWriteHandle)) {
                        fclose($chunkWriteHandle);
                    }
                }

                if ($parsedChecksum !== null && $hashContext !== null) {
                    $actualRawDigest = hash_final($hashContext, true);
                    if (! hash_equals($parsedChecksum['digest'], $actualRawDigest)) {
                        throw ResumableUploadException::checksumMismatch(
                            'Upload chunk checksum mismatch.',
                            statusCode: 460,
                            sessionId: $session->id,
                        );
                    }
                }
            }

            try {
                $lockAcquired = (bool) $lock->block(self::LOCK_WAIT_SECONDS);
            } catch (LockTimeoutException) {
                throw ResumableUploadException::sessionNotActive(
                    $session->id,
                    $session->status->value,
                    'Upload session is currently busy processing another chunk.',
                );
            }

            if (! $lockAcquired) {
                throw ResumableUploadException::sessionNotActive(
                    $session->id,
                    $session->status->value,
                    'Upload session is currently busy processing another chunk.',
                );
            }

            $fresh = $session->newQuery()->where('id', $session->id)->first();
            if (! $fresh instanceof FormUploadSession) {
                throw ResumableUploadException::notFound();
            }

            if ($fresh->expires_at->isPast()) {
                $this->deleteStagingFile($fresh);
                $fresh->status = UploadSessionStatus::Expired;
                $fresh->save();
                $expiredToDispatch = new ResumableUploadExpired(
                    sessionId: $fresh->id,
                    protocol: $fresh->protocol,
                    size: $fresh->upload_length,
                    formKey: $fresh->form_key,
                    fieldPath: $fresh->field_path,
                    tenantId: $fresh->tenant_id,
                );

                throw ResumableUploadException::expired($fresh->id);
            }

            if ($fresh->status !== UploadSessionStatus::Active) {
                throw ResumableUploadException::sessionNotActive($fresh->id, $fresh->status->value);
            }

            if ($expectedOffset !== $fresh->upload_offset) {
                throw ResumableUploadException::offsetMismatch($expectedOffset, $fresh->upload_offset, $fresh->id);
            }

            $remainingBytes = $fresh->upload_length - $fresh->upload_offset;
            if ($remainingBytes < 0 || $chunkBytes > $remainingBytes) {
                throw ResumableUploadException::payloadTooLarge(
                    $remainingBytes < 0
                        ? 'Upload already exceeds declared Upload-Length.'
                        : 'Upload chunk would exceed declared Upload-Length.',
                    $fresh->id,
                );
            }

            if ($chunkBytes > 0 && $tempChunkPath !== null) {
                $stagingAbsolutePath = $this->resolveAbsolutePath($fresh->disk, $fresh->path);
                $parentDir = dirname($stagingAbsolutePath);
                if (! is_dir($parentDir) && ! @mkdir($parentDir, 0755, true) && ! is_dir($parentDir)) {
                    throw new \RuntimeException('Unable to create tus staging directory.');
                }

                $stagingHandle = @fopen($stagingAbsolutePath, is_file($stagingAbsolutePath) ? 'c+b' : 'w+b');
                if ($stagingHandle === false) {
                    throw new \RuntimeException('Unable to open tus staging file for append.');
                }

                $chunkReadHandle = @fopen($tempChunkPath, 'rb');
                if ($chunkReadHandle === false) {
                    fclose($stagingHandle);

                    throw new \RuntimeException('Unable to re-open verified chunk file.');
                }

                try {
                    if (! flock($stagingHandle, LOCK_EX)) {
                        throw new \RuntimeException('Unable to acquire exclusive lock on tus staging file.');
                    }

                    try {
                        if (! ftruncate($stagingHandle, max(0, $fresh->upload_offset))) {
                            throw new \RuntimeException('Unable to align tus staging file offset.');
                        }

                        if (fseek($stagingHandle, $fresh->upload_offset, SEEK_SET) !== 0) {
                            throw new \RuntimeException('Unable to seek to tus staging file offset.');
                        }

                        $copied = stream_copy_to_stream($chunkReadHandle, $stagingHandle);
                        if ($copied === false || $copied !== $chunkBytes) {
                            throw new \RuntimeException('Failed to append verified chunk to tus staging file.');
                        }

                        fflush($stagingHandle);
                    } finally {
                        flock($stagingHandle, LOCK_UN);
                    }
                } finally {
                    if (is_resource($chunkReadHandle)) {
                        fclose($chunkReadHandle);
                    }
                    if (is_resource($stagingHandle)) {
                        fclose($stagingHandle);
                    }
                }
            }

            $fresh->upload_offset += $chunkBytes;
            $fresh->save();

            return $fresh;
        } finally {
            // Every temp and staging handle is guaranteed closed before unlinking (Windows safety).
            if ($tempChunkPath !== null && is_file($tempChunkPath)) {
                @unlink($tempChunkPath);
            }

            if ($lockAcquired) {
                $lock->release();
            }

            if ($expiredToDispatch !== null) {
                $this->dispatchEvent($expiredToDispatch);
            }
        }
    }

    public function status(FormUploadSession $session): UploadProgress
    {
        return new UploadProgress(
            sessionId: $session->id,
            protocol: self::PROTOCOL,
            status: $session->status,
            uploadLength: $session->upload_length,
            uploadOffset: $session->upload_offset,
            expiresAt: $session->expires_at,
        );
    }

    public function complete(FormUploadSession $session, CompleteUploadRequest $request): CompletedObject
    {
        if ($session->upload_offset !== $session->upload_length) {
            throw ResumableUploadException::uploadIncomplete($session->upload_offset, $session->id);
        }

        $absolutePath = $this->resolveAbsolutePath($session->disk, $session->path);
        clearstatcache(true, $absolutePath);

        if (! is_file($absolutePath)) {
            throw ResumableUploadException::uploadIncomplete(0, $session->id, 'Upload staging file is missing.');
        }

        $actualSize = filesize($absolutePath);
        if ($actualSize === false || $actualSize !== $session->upload_length) {
            throw ResumableUploadException::checksumMismatch(
                'Finalized staging file size does not match declared Upload-Length.',
                statusCode: 409,
                sessionId: $session->id,
            );
        }

        return new CompletedObject(
            disk: $session->disk,
            path: $session->path,
            size: $actualSize,
        );
    }

    public function abort(FormUploadSession $session): void
    {
        $lock = Cache::lock("fb:tus:{$session->id}", self::LOCK_SECONDS);
        try {
            $acquired = (bool) $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw ResumableUploadException::sessionNotActive(
                $session->id,
                $session->status->value,
                'Upload session is currently busy.',
            );
        }

        if (! $acquired) {
            throw ResumableUploadException::sessionNotActive(
                $session->id,
                $session->status->value,
                'Upload session is currently busy.',
            );
        }

        $abortedEvent = null;

        try {
            $fresh = $session->newQuery()->where('id', $session->id)->first();
            if (! $fresh instanceof FormUploadSession) {
                return;
            }

            $this->deleteStagingFile($fresh);

            if (! $fresh->status->isTerminal()) {
                $fresh->status = UploadSessionStatus::Aborted;
                $fresh->save();

                $abortedEvent = new ResumableUploadAborted(
                    sessionId: $fresh->id,
                    protocol: self::PROTOCOL,
                    size: $fresh->upload_length,
                    formKey: $fresh->form_key,
                    fieldPath: $fresh->field_path,
                    tenantId: $fresh->tenant_id,
                );
            }
        } finally {
            $lock->release();
        }

        if ($abortedEvent !== null) {
            $this->dispatchEvent($abortedEvent);
        }
    }

    public function deleteStagingFile(FormUploadSession $session): bool
    {
        if ($session->disk === '' || $session->path === '') {
            return true;
        }

        try {
            $storage = Storage::disk($session->disk);
            if (! $storage->exists($session->path)) {
                return true;
            }

            return $storage->delete($session->path);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Parse a tus Upload-Metadata header into a decoded associative array.
     *
     * @return array<string, string>
     */
    public function parseUploadMetadata(string $header): array
    {
        $metadata = [];
        $trimmedHeader = trim($header);
        if ($trimmedHeader === '') {
            return $metadata;
        }

        foreach (explode(',', $trimmedHeader) as $pair) {
            $trimmedPair = trim($pair);
            if ($trimmedPair === '') {
                continue;
            }

            $parts = preg_split('/\s+/', $trimmedPair, 2);
            if (! is_array($parts) || $parts[0] === '') {
                continue;
            }

            $key = strtolower(trim($parts[0]));
            if ($key === '' || preg_match('/^[a-z0-9_-]+$/', $key) !== 1) {
                continue;
            }

            if (! isset($parts[1]) || $parts[1] === '') {
                $metadata[$key] = '';

                continue;
            }

            $decoded = base64_decode(trim($parts[1]), true);
            if (! is_string($decoded)) {
                throw ResumableUploadException::invalidRequest("Invalid base64 value in Upload-Metadata key [{$key}].", 400);
            }

            $metadata[$key] = $decoded;
        }

        return $metadata;
    }

    /**
     * Parse and validate a tus Upload-Checksum header (`<algorithm> <base64-digest>`).
     *
     * @return array{algorithm: string, digest: string}
     */
    public function parseUploadChecksum(string $header, ?string $sessionId = null): array
    {
        $parts = preg_split('/\s+/', trim($header), 2);
        if (! is_array($parts) || count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw ResumableUploadException::invalidRequest('Malformed Upload-Checksum header.', 400, sessionId: $sessionId);
        }

        $algorithm = strtolower(trim($parts[0]));
        if (! in_array($algorithm, $this->supportedChecksumAlgorithms(), true)) {
            throw ResumableUploadException::invalidRequest(
                "Unsupported Upload-Checksum algorithm [{$algorithm}].",
                400,
                sessionId: $sessionId,
            );
        }

        $digest = base64_decode(trim($parts[1]), true);
        $expectedLength = self::DIGEST_BYTE_LENGTHS[$algorithm] ?? null;
        if (! is_string($digest) || $expectedLength === null || strlen($digest) !== $expectedLength) {
            throw ResumableUploadException::invalidRequest(
                "Invalid Upload-Checksum digest for algorithm [{$algorithm}].",
                400,
                sessionId: $sessionId,
            );
        }

        return [
            'algorithm' => $algorithm,
            'digest' => $digest,
        ];
    }

    /**
     * @return list<string>
     */
    public function supportedChecksumAlgorithms(): array
    {
        $raw = $this->readConfig('form-builder.resumable_uploads.tus.checksum_algorithms', self::DEFAULT_CHECKSUM_ALGORITHMS);
        if (! is_array($raw) || $raw === []) {
            return self::DEFAULT_CHECKSUM_ALGORITHMS;
        }

        /** @var list<string> $algorithms */
        $algorithms = [];
        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $normalized = strtolower(trim($entry));
            if (array_key_exists($normalized, self::DIGEST_BYTE_LENGTHS) && ! in_array($normalized, $algorithms, true)) {
                $algorithms[] = $normalized;
            }
        }

        return $algorithms !== [] ? $algorithms : self::DEFAULT_CHECKSUM_ALGORITHMS;
    }

    public function chunkSizeBytes(): int
    {
        return $this->positiveInt(
            $this->readConfig('form-builder.resumable_uploads.tus.chunk_size', self::DEFAULT_CHUNK_SIZE),
            self::DEFAULT_CHUNK_SIZE,
        );
    }

    public function maxSizeBytes(): int
    {
        return $this->positiveInt(
            $this->readConfig('form-builder.resumable_uploads.tus.max_size', self::DEFAULT_MAX_SIZE),
            self::DEFAULT_MAX_SIZE,
        );
    }

    public function sessionTtlHours(): int
    {
        return $this->positiveInt(
            $this->readConfig('form-builder.resumable_uploads.session_ttl_hours', self::DEFAULT_SESSION_TTL_HOURS),
            self::DEFAULT_SESSION_TTL_HOURS,
        );
    }

    public function stagingDisk(): string
    {
        $raw = $this->readConfig('form-builder.resumable_uploads.tus.staging_disk', 'local');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'local';
    }

    public function stagingDirectory(): string
    {
        $raw = $this->readConfig('form-builder.resumable_uploads.tus.staging_directory', 'form-builder/tus');
        $normalized = is_string($raw) ? trim(str_replace('\\', '/', $raw), '/') : '';

        return $normalized !== '' ? $normalized : 'form-builder/tus';
    }

    private function maxActiveSessionsPerOwner(): int
    {
        return $this->positiveInt(
            $this->readConfig('form-builder.resumable_uploads.max_active_sessions_per_owner', self::DEFAULT_MAX_ACTIVE_SESSIONS),
            self::DEFAULT_MAX_ACTIVE_SESSIONS,
        );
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

    private function assertLocalStagingDisk(string $disk): void
    {
        $driver = $this->readConfig("filesystems.disks.{$disk}.driver", 'local');
        if (is_string($driver) && strtolower(trim($driver)) !== 'local') {
            throw new \InvalidArgumentException("tus staging disk [{$disk}] must use the 'local' driver.");
        }
    }

    private function resolveAbsolutePath(string $disk, string $relativePath): string
    {
        return Storage::disk($disk)->path($relativePath);
    }

    private function createTempChunkFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fbtus_');
        if ($path === false) {
            throw new \RuntimeException('Unable to allocate temporary chunk file.');
        }

        return $path;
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
