<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence\Media;

use Eidos\Forms\Contracts\MediaLibraryAdapterContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Persistence\FormTransactionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class SpatieMediaLibraryAdapter implements MediaLibraryAdapterContract
{
    public const DEFAULT_MEDIA_MODEL = 'Spatie\\MediaLibrary\\MediaCollections\\Models\\Media';

    private const HAS_MEDIA_INTERFACE = 'Spatie\\MediaLibrary\\HasMedia';

    /** @var list<string> */
    private const array BLOCKED_EXTENSIONS = [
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

    public function __construct(
        private readonly string $defaultCollection = 'default',
        private readonly string $mediaModelClass = self::DEFAULT_MEDIA_MODEL,
    ) {}

    public function name(): string
    {
        return 'spatie';
    }

    public function store(
        string $sourcePath,
        MediaUploadMeta $meta,
        ?Model $model = null,
        ?FormTransactionManager $transactions = null,
    ): MediaReference {
        $hasMediaInterface = $this->hasMediaInterface();
        if (! interface_exists($hasMediaInterface)) {
            $key = 'form-builder::form-builder.errors.media_adapter_unavailable';
            $translated = trans($key);
            $message = is_string($translated) && $translated !== '' && $translated !== $key
                ? $translated
                : 'The [spatie/laravel-medialibrary] package is not installed. Install it or change [form-builder.uploads.media_adapter] in config/form-builder.php.';

            throw new FormBuilderException($message, 'media_adapter_unavailable', 500);
        }

        if ($model === null || ! is_a($model, $hasMediaInterface) || ! $model->exists) {
            throw new FormBuilderException(
                'The target model must be a persisted model implementing Spatie\\MediaLibrary\\HasMedia to use the spatie media adapter.',
                'media_model_invalid',
                422,
            );
        }

        [$fileToAttach, $temporaryCopy] = $this->resolveAttachableFile($sourcePath, $meta);

        try {
            $adder = $this->invoke($model, 'addMedia', [$fileToAttach]);
            if (! is_object($adder)) {
                throw new FormBuilderException(
                    'Spatie Media Library failed to initialize a FileAdder instance.',
                    'media_adapter_error',
                    500,
                );
            }

            if (method_exists($adder, 'preservingOriginal')) {
                $adder = $this->applyFluent($adder, 'preservingOriginal');
            }

            $safeExtension = $this->resolveSafeExtension($meta);
            $storageFileName = Str::uuid()->toString().($safeExtension !== '' ? '.'.$safeExtension : '');
            $displayName = $this->sanitizeFileName($meta->originalName);

            if (method_exists($adder, 'usingName')) {
                $adder = $this->applyFluent($adder, 'usingName', [$displayName]);
            }

            if (method_exists($adder, 'usingFileName')) {
                $adder = $this->applyFluent($adder, 'usingFileName', [$storageFileName]);
            }

            if ($meta->customProperties !== [] && method_exists($adder, 'withCustomProperties')) {
                $adder = $this->applyFluent($adder, 'withCustomProperties', [$meta->customProperties]);
            }

            $collection = $meta->collection !== null && $meta->collection !== ''
                ? $meta->collection
                : $this->defaultCollection;
            $collectionArgs = $meta->targetDisk !== null && $meta->targetDisk !== ''
                ? [$collection, $meta->targetDisk]
                : [$collection];

            $media = $this->invoke($adder, 'toMediaCollection', $collectionArgs);
            if (! is_object($media)) {
                throw new FormBuilderException(
                    'Spatie Media Library failed to store the uploaded media item.',
                    'media_adapter_error',
                    500,
                );
            }
        } finally {
            if ($temporaryCopy !== null && is_file($temporaryCopy)) {
                @unlink($temporaryCopy);
            }
        }

        $mediaId = $this->extractMediaId($media);
        $mediaDisk = $this->extractStringProperty($media, 'disk') ?? $meta->targetDisk;
        $relativePath = $this->extractRelativePath($media);
        $storedPath = $relativePath ?? $this->extractFallbackPath($media) ?? '';
        $mediaUrl = $this->extractUrl($media);
        $mediaMime = $this->extractStringProperty($media, 'mime_type') ?? $meta->mime;
        $mediaSize = $this->extractIntProperty($media, 'size') ?? $meta->size;

        if ($transactions !== null) {
            if (method_exists($media, 'delete')) {
                $transactions->onRollback(function () use ($media): void {
                    $this->invoke($media, 'delete');
                });
            } elseif ($mediaDisk !== null && $mediaDisk !== '' && $relativePath !== null) {
                $transactions->trackFile($mediaDisk, $relativePath, $meta->formId);
            }
        }

        return new MediaReference(
            adapter: $this->name(),
            path: $storedPath,
            disk: $mediaDisk,
            id: $mediaId,
            collection: $collection,
            url: $mediaUrl,
            originalName: $meta->originalName,
            mime: $mediaMime,
            size: $mediaSize,
            meta: [
                'width' => $meta->width,
                'height' => $meta->height,
            ],
        );
    }

    public function delete(MediaReference $reference): bool
    {
        if ($reference->id !== null && $reference->id !== '' && class_exists($this->mediaModelClass)) {
            $query = $this->invoke($this->mediaModelClass, 'query');
            if (is_object($query) && method_exists($query, 'find')) {
                $media = $this->invoke($query, 'find', [$reference->id]);
                if (is_object($media) && method_exists($media, 'delete')) {
                    $deleted = $this->invoke($media, 'delete');

                    return $deleted !== false;
                }
            }
        }

        if ($reference->disk !== null && $reference->disk !== '' && $reference->path !== '') {
            $normalizedPath = str_replace('\\', '/', $reference->path);
            if ($this->isRelativePath($normalizedPath)) {
                return Storage::disk($reference->disk)->delete($normalizedPath);
            }
        }

        return false;
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function resolveAttachableFile(string $sourcePath, MediaUploadMeta $meta): array
    {
        if ($sourcePath !== '' && is_file($sourcePath) && is_readable($sourcePath)) {
            return [$sourcePath, null];
        }

        if ($meta->tempDisk === '' || $meta->tempPath === '') {
            throw new FormBuilderException(
                'The source upload file could not be read for Spatie Media Library storage.',
                'media_source_unreadable',
                422,
            );
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'fbmedia_');
        if ($tmpFile === false) {
            throw new FormBuilderException(
                'Unable to allocate a temporary file for media promotion.',
                'media_adapter_error',
                500,
            );
        }

        $tempStorage = Storage::disk($meta->tempDisk);
        $readStream = $tempStorage->readStream($meta->tempPath);
        $written = false;

        if (is_resource($readStream)) {
            $writeStream = fopen($tmpFile, 'wb');
            if ($writeStream !== false) {
                try {
                    $written = stream_copy_to_stream($readStream, $writeStream) !== false;
                } finally {
                    fclose($writeStream);
                    fclose($readStream);
                }
            } else {
                fclose($readStream);
            }
        } else {
            $contents = $tempStorage->get($meta->tempPath);
            if (is_string($contents)) {
                $written = file_put_contents($tmpFile, $contents) !== false;
            }
        }

        if (! $written) {
            @unlink($tmpFile);

            throw new FormBuilderException(
                'Failed to read temporary upload contents for Spatie Media Library promotion.',
                'media_source_unreadable',
                422,
            );
        }

        return [$tmpFile, $tmpFile];
    }

    /**
     * @param  list<mixed>  $arguments
     */
    private function applyFluent(object $target, string $method, array $arguments = []): object
    {
        $result = $this->invoke($target, $method, $arguments);

        return is_object($result) ? $result : $target;
    }

    /**
     * @param  list<mixed>  $arguments
     */
    private function invoke(object|string $target, string $method, array $arguments = []): mixed
    {
        $callback = [$target, $method];
        if (! is_callable($callback)) {
            throw new FormBuilderException(
                "Media library method [{$method}] is not available on the installed Spatie Media Library package.",
                'media_adapter_error',
                500,
            );
        }

        return $callback(...$arguments);
    }

    private function extractMediaId(object $media): ?string
    {
        if (method_exists($media, 'getKey')) {
            $key = $this->invoke($media, 'getKey');
            if (is_scalar($key) && (string) $key !== '') {
                return (string) $key;
            }
        }

        if (isset($media->id) && is_scalar($media->id) && (string) $media->id !== '') {
            return (string) $media->id;
        }

        return null;
    }

    private function extractRelativePath(object $media): ?string
    {
        if (! method_exists($media, 'getPathRelativeToRoot')) {
            return null;
        }

        $relative = $this->invoke($media, 'getPathRelativeToRoot');
        if (! is_string($relative) || trim($relative) === '') {
            return null;
        }

        $normalized = str_replace('\\', '/', trim($relative));

        return $this->isRelativePath($normalized) ? $normalized : null;
    }

    private function extractFallbackPath(object $media): ?string
    {
        if (! method_exists($media, 'getPath')) {
            return null;
        }

        $path = $this->invoke($media, 'getPath');
        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        $normalized = str_replace('\\', '/', trim($path));

        return $this->isRelativePath($normalized) ? $normalized : null;
    }

    private function extractUrl(object $media): ?string
    {
        if (! method_exists($media, 'getUrl')) {
            return null;
        }

        try {
            $url = $this->invoke($media, 'getUrl');
        } catch (\Throwable) {
            return null;
        }

        return is_string($url) && trim($url) !== '' ? trim($url) : null;
    }

    private function extractStringProperty(object $object, string $property): ?string
    {
        if (! isset($object->{$property}) || ! is_string($object->{$property})) {
            return null;
        }

        $trimmed = trim($object->{$property});

        return $trimmed !== '' ? $trimmed : null;
    }

    private function extractIntProperty(object $object, string $property): ?int
    {
        if (! isset($object->{$property})) {
            return null;
        }

        $value = $object->{$property};
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_numeric($value)) {
            return max(0, (int) $value);
        }

        return null;
    }

    private function isRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_starts_with($path, '\\')) {
            return false;
        }

        if (preg_match('/^[A-Za-z]:[\/\\\\]/', $path) === 1) {
            return false;
        }

        return ! str_contains('/'.$path.'/', '/../');
    }

    private function resolveSafeExtension(MediaUploadMeta $meta): string
    {
        $tempExt = strtolower(pathinfo($meta->tempPath, PATHINFO_EXTENSION));
        if ($this->isSafeExtension($tempExt)) {
            return $tempExt;
        }

        $mimeExt = $this->extensionForMime($meta->mime);
        if ($this->isSafeExtension($mimeExt)) {
            return $mimeExt;
        }

        $sanitizedOriginal = $this->sanitizeFileName($meta->originalName);
        if ($sanitizedOriginal !== 'upload') {
            $originalExt = strtolower(pathinfo($sanitizedOriginal, PATHINFO_EXTENSION));
            if ($this->isSafeExtension($originalExt)) {
                return $originalExt;
            }
        }

        return '';
    }

    private function extensionForMime(string $mime): string
    {
        return match (strtolower(trim($mime))) {
            'image/jpeg', 'image/pjpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/avif' => 'avif',
            'image/tiff' => 'tiff',
            'application/pdf' => 'pdf',
            'text/plain' => 'txt',
            'text/csv', 'application/csv', 'text/x-csv' => 'csv',
            'application/json', 'text/json' => 'json',
            'text/markdown', 'text/x-markdown' => 'md',
            'application/zip' => 'zip',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            default => '',
        };
    }

    private function isSafeExtension(string $extension): bool
    {
        return $extension !== ''
            && preg_match('/^[a-z0-9]{1,10}\z/', $extension) === 1
            && ! in_array($extension, self::BLOCKED_EXTENSIONS, true);
    }

    private function sanitizeFileName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $cleaned = preg_replace('/[\x00-\x1F\x7F";]+/', '', $base) ?? 'upload';
        $trimmed = rtrim(ltrim($cleaned), ". \t");

        if ($trimmed === '' || $trimmed === '.' || $trimmed === '..' || str_starts_with($trimmed, '.')) {
            return 'upload';
        }

        $lower = strtolower($trimmed);
        if (in_array($lower, ['.htaccess', '.htpasswd', '.user.ini', 'user.ini'], true) || str_ends_with($lower, '.user.ini')) {
            return 'upload';
        }

        $ext = strtolower(pathinfo($trimmed, PATHINFO_EXTENSION));
        if ($ext !== '' && in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
            $stem = rtrim(trim(pathinfo($trimmed, PATHINFO_FILENAME)), ". \t");
            if ($stem === '' || $stem === '.' || $stem === '..' || str_starts_with($stem, '.')) {
                return 'upload';
            }

            $trimmed = $stem;
        }

        return Str::substr($trimmed, 0, 255);
    }

    // Returned as plain string so PHPStan does not report class.notFound without spatie/laravel-medialibrary.
    private function hasMediaInterface(): string
    {
        return self::HAS_MEDIA_INTERFACE;
    }
}
