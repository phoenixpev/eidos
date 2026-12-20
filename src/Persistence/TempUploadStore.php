<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\TempFileUploaded;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TempUploadStore
{
    private const BLOCKED_EXTENSIONS = [
        'php',
        'php3',
        'php4',
        'php5',
        'php7',
        'php8',
        'phtml',
        'phar',
        'exe',
        'bat',
        'cmd',
        'sh',
        'js',
        'html',
        'htm',
        'htaccess',
        'svgz',
    ];

    private const TOKEN_PATTERN = '/^tmp_([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i';

    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Validate and store an uploaded file as a temporary upload with a JSON sidecar.
     *
     * @param list<string>|null $acceptedTypes
     * @param array{width?: int, height?: int}|null $minDimensions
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
     *     previewUrl: string|null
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

        $size = (int) ($file->getSize() ?: 0);
        if ($maxSizeKb !== null && $size > ($maxSizeKb * 1024)) {
            throw ValidationException::withMessages([
                'file' => ["The uploaded file must not exceed {$maxSizeKb} KB."],
            ]);
        }

        [$width, $height] = $this->extractImageDimensions($file, $mime);
        if ($minDimensions !== null) {
            $minWidth = max(0, (int) ($minDimensions['width'] ?? 0));
            $minHeight = max(0, (int) ($minDimensions['height'] ?? 0));

            if ($width === null || $height === null || $width < $minWidth || $height < $minHeight) {
                throw ValidationException::withMessages([
                    'file' => ["The image must be at least {$minWidth}x{$minHeight} pixels."],
                ]);
            }
        }

        $tempDisk = $disk !== null && $disk !== '' ? $disk : $this->defaultTempDisk();
        $tempDir = $this->normalizeDirectory($directory !== null && $directory !== '' ? $directory : $this->defaultTempDirectory());

        $uuid = Str::uuid()->toString();
        $token = 'tmp_'.$uuid;
        $storageExt = $this->resolveSafeStorageExtension($guessedExtension, $clientExtension);
        $storedPath = $this->normalizePath($tempDir.'/'.$uuid.($storageExt !== '' ? '.'.$storageExt : ''));
        $metaPath = $this->normalizePath($tempDir.'/'.$uuid.'.meta.json');

        $storage = Storage::disk($tempDisk);
        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
            throw ValidationException::withMessages([
                'file' => ['Unable to read the uploaded file.'],
            ]);
        }

        $stream = fopen($realPath, 'rb');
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

        if (! $stored) {
            throw new \RuntimeException('Failed to persist temporary uploaded file.');
        }

        $createdAt = CarbonImmutable::now('UTC')->format(DATE_ATOM);

        $metadata = [
            'token' => $token,
            'disk' => $tempDisk,
            'ownerKey' => $ownerKey,
            'formId' => $formId,
            'fieldPath' => $fieldPath,
            'originalName' => $originalName,
            'mime' => $mime,
            'size' => $size,
            'width' => $width,
            'height' => $height,
            'storedPath' => $storedPath,
            'createdAt' => $createdAt,
        ];

        $metaWritten = $storage->put($metaPath, json_encode($metadata, JSON_THROW_ON_ERROR));
        if (! $metaWritten) {
            $storage->delete($storedPath);

            throw new \RuntimeException('Failed to persist temporary upload metadata.');
        }

        $this->dispatchEvent(new TempFileUploaded(
            formId: $formId,
            fieldPath: $fieldPath,
            token: $token,
            ownerKey: $ownerKey,
            mime: $mime,
            size: $size,
            disk: $tempDisk,
            path: $storedPath,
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
            'previewUrl' => $this->buildPreviewUrl($formId, $token),
        ];
    }

    /**
     * Load temporary upload metadata scoped to `ownerKey` and `formId`.
     *
     * @return array<string, mixed>
     */
    public function find(string $token, string $ownerKey, string $formId): array
    {
        $metadata = $this->readVerifiedMetadata($token);

        if (
            ! is_string($metadata['formId'] ?? null)
            || ! hash_equals($metadata['formId'], $formId)
            || ! is_string($metadata['ownerKey'] ?? null)
            || ! hash_equals($metadata['ownerKey'], $ownerKey)
        ) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        return $metadata;
    }

    /**
     * Load temporary upload metadata for signed preview responses (`signed` middleware verifies URL).
     *
     * @return array<string, mixed>
     */
    public function findForPreview(string $token, string $formId): array
    {
        $metadata = $this->readVerifiedMetadata($token);

        if (! is_string($metadata['formId'] ?? null) || ! hash_equals($metadata['formId'], $formId)) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        return $metadata;
    }

    public function delete(string $token, string $ownerKey, string $formId): bool
    {
        try {
            $uuid = $this->extractUuid($token);
            $metadata = $this->find($token, $ownerKey, $formId);
        } catch (InvalidUploadTokenException) {
            return false;
        }

        $disk = $this->resolveDiskFromMeta($metadata);
        $storedPath = is_string($metadata['storedPath'] ?? null) ? $this->normalizePath($metadata['storedPath']) : '';
        $metaPath = $this->metaPathForUuid($uuid, $storedPath);

        $storage = Storage::disk($disk);
        if ($storedPath !== '' && $storage->exists($storedPath)) {
            $storage->delete($storedPath);
        }

        if ($storage->exists($metaPath)) {
            $storage->delete($metaPath);
        }

        return true;
    }

    public function promote(
        string $token,
        string $ownerKey,
        string $formId,
        string $fieldPath,
        ?string $disk,
        ?string $directory,
        FormTransactionManager $transactions,
    ): string {
        $uuid = $this->extractUuid($token);
        $metadata = $this->find($token, $ownerKey, $formId);

        if (! is_string($metadata['fieldPath'] ?? null) || ! hash_equals($metadata['fieldPath'], $fieldPath)) {
            throw new InvalidUploadTokenException('The upload token does not match the target field.');
        }

        $tempDisk = $this->resolveDiskFromMeta($metadata);
        $storedPath = is_string($metadata['storedPath'] ?? null) ? $this->normalizePath($metadata['storedPath']) : '';
        $metaPath = $this->metaPathForUuid($uuid, $storedPath);

        $tempStorage = Storage::disk($tempDisk);
        if ($storedPath === '' || ! $tempStorage->exists($storedPath)) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        $targetDisk = $disk !== null && $disk !== '' ? $disk : $this->defaultPermanentDisk();
        $targetDir = $this->normalizeDirectory($directory !== null && $directory !== '' ? $directory : 'uploads');

        $rawExtension = strtolower(pathinfo($storedPath, PATHINFO_EXTENSION));
        $safeExtension = $this->isSafeStorageExtension($rawExtension) ? $rawExtension : '';
        $targetPath = $this->normalizePath($targetDir.'/'.Str::uuid()->toString().($safeExtension !== '' ? '.'.$safeExtension : ''));

        $targetStorage = Storage::disk($targetDisk);
        $stream = $tempStorage->readStream($storedPath);

        if (is_resource($stream)) {
            try {
                $copied = $targetStorage->writeStream($targetPath, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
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

        $transactions->trackFile($targetDisk, $targetPath);

        $transactions->afterCommit(static function () use ($tempDisk, $storedPath, $metaPath): void {
            $cleanupStorage = Storage::disk($tempDisk);
            if ($cleanupStorage->exists($storedPath)) {
                $cleanupStorage->delete($storedPath);
            }
            if ($cleanupStorage->exists($metaPath)) {
                $cleanupStorage->delete($metaPath);
            }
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

        if (! $storage->exists($tempDir)) {
            return 0;
        }

        $files = array_map(fn (string $path): string => $this->normalizePath($path), $storage->files($tempDir));
        $referencedFiles = [];
        $deletedCount = 0;

        foreach ($files as $filePath) {
            if (! str_ends_with($filePath, '.meta.json')) {
                continue;
            }

            $rawMeta = $storage->get($filePath);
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

            $timestamp ??= $storage->lastModified($filePath);

            if ($timestamp <= $cutoff) {
                if ($storedPath !== null && $storedPath !== '' && $storage->exists($storedPath)) {
                    $storage->delete($storedPath);
                }
                $storage->delete($filePath);
                $deletedCount++;
            } elseif ($storedPath !== null && $storedPath !== '') {
                $referencedFiles[$storedPath] = true;
            }
        }

        foreach ($files as $filePath) {
            if (str_ends_with($filePath, '.meta.json') || isset($referencedFiles[$filePath])) {
                continue;
            }

            if ($storage->lastModified($filePath) <= $cutoff) {
                $storage->delete($filePath);
                $deletedCount++;
            }
        }

        return $deletedCount;
    }

    /**
     * @return array<string, mixed>
     */
    private function readVerifiedMetadata(string $token): array
    {
        $uuid = $this->extractUuid($token);
        $tempDisk = $this->defaultTempDisk();
        $metaPath = $this->normalizePath($this->defaultTempDirectory().'/'.$uuid.'.meta.json');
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
        $storedPath = is_string($decoded['storedPath'] ?? null) ? $this->normalizePath($decoded['storedPath']) : '';
        $resolvedDisk = $this->resolveDiskFromMeta($decoded);
        $fileStorage = Storage::disk($resolvedDisk);

        if ($storedPath === '' || ! $fileStorage->exists($storedPath)) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        $decoded['disk'] = $resolvedDisk;
        $decoded['storedPath'] = $storedPath;
        $decoded['name'] = is_string($decoded['originalName'] ?? null) ? $decoded['originalName'] : '';

        return $decoded;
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
        if (strtolower(basename($originalName)) === '.htaccess') {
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
     * @param list<string> $acceptedTypes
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
                if ($ext !== '' && ($clientExtension === $ext || $guessedExtension === $ext)) {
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

            if ($clientExtension === $rule || $guessedExtension === $rule) {
                return true;
            }
        }

        return false;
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

        $width = isset($info[0]) && is_int($info[0]) && $info[0] > 0 ? $info[0] : null;
        $height = isset($info[1]) && is_int($info[1]) && $info[1] > 0 ? $info[1] : null;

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

    private function buildPreviewUrl(string $formId, string $token): ?string
    {
        try {
            if (! Route::has('form-builder.uploads.preview')) {
                return null;
            }

            $ttlMinutes = $this->defaultPreviewTtlMinutes();

            return URL::temporarySignedRoute(
                'form-builder.uploads.preview',
                CarbonImmutable::now('UTC')->addMinutes($ttlMinutes),
                ['formKey' => $formId, 'token' => $token],
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $metadata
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

    private function normalizeDirectory(string $directory): string
    {
        $normalized = trim($this->normalizePath($directory), '/');

        return $normalized !== '' ? $normalized : 'form-builder/tmp';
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

    private function defaultPruneAfterHours(): int
    {
        $hours = $this->readConfig('form-builder.uploads.prune_after_hours', 24);

        return is_int($hours) && $hours > 0 ? $hours : (is_numeric($hours) && (int) $hours > 0 ? (int) $hours : 24);
    }

    private function defaultPreviewTtlMinutes(): int
    {
        $minutes = $this->readConfig('form-builder.uploads.preview_ttl_minutes', 120);

        return is_int($minutes) && $minutes > 0 ? $minutes : (is_numeric($minutes) && (int) $minutes > 0 ? (int) $minutes : 120);
    }

    private function readConfig(string $key, mixed $default): mixed
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $config = $this->container->make('config');
        if (! $config instanceof ConfigRepository) {
            return $default;
        }

        return $config->get($key, $default);
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $dispatcher = $this->container->make('events');
        if (is_object($dispatcher) && method_exists($dispatcher, 'dispatch')) {
            $dispatcher->dispatch($event);
        }
    }
}
