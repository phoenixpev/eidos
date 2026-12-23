<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence\Media;

use Eidos\Forms\Contracts\MediaLibraryAdapterContract;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class DefaultStorageMediaAdapter implements MediaLibraryAdapterContract
{
    /** @var list<string> */
    public const array BLOCKED_EXTENSIONS = [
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
        private readonly string $defaultDisk = 'local',
        private readonly string $defaultDirectory = 'uploads',
    ) {}

    public function name(): string
    {
        return 'default';
    }

    public function store(
        string $sourcePath,
        MediaUploadMeta $meta,
        ?Model $model = null,
        ?FormTransactionManager $transactions = null,
    ): MediaReference {
        $targetDisk = $meta->targetDisk !== null && $meta->targetDisk !== ''
            ? $meta->targetDisk
            : $this->defaultDisk;
        $targetDirectory = $this->normalizeDirectory($meta->targetDirectory ?? $this->defaultDirectory);
        $tenantSegment = TenantContext::pathSegment($meta->tenantId);
        if ($tenantSegment !== null && ! in_array($tenantSegment, explode('/', $targetDirectory), true)) {
            $targetDirectory = $this->normalizePath($targetDirectory.'/'.$tenantSegment);
        }

        $extension = $this->resolveSafeExtension($meta->tempPath, $meta->originalName);
        $targetPath = $this->normalizePath(
            $targetDirectory.'/'.Str::uuid()->toString().($extension !== '' ? '.'.$extension : ''),
        );

        $targetStorage = Storage::disk($targetDisk);
        $copied = $this->copySourceToTarget($sourcePath, $meta, $targetStorage, $targetPath);

        if (! $copied) {
            throw new RuntimeException('Failed to persist uploaded file to permanent storage.');
        }

        $transactions?->trackFile($targetDisk, $targetPath, $meta->formId);

        return new MediaReference(
            adapter: $this->name(),
            path: $targetPath,
            disk: $targetDisk,
            originalName: $meta->originalName,
            mime: $meta->mime,
            size: $meta->size,
            meta: [
                'width' => $meta->width,
                'height' => $meta->height,
            ],
        );
    }

    public function delete(MediaReference $reference): bool
    {
        if ($reference->disk === null || $reference->disk === '' || $reference->path === '') {
            return false;
        }

        return Storage::disk($reference->disk)->delete($this->normalizePath($reference->path));
    }

    private function copySourceToTarget(
        string $sourcePath,
        MediaUploadMeta $meta,
        Filesystem $targetStorage,
        string $targetPath,
    ): bool {
        if ($sourcePath !== '' && is_file($sourcePath) && is_readable($sourcePath)) {
            $stream = fopen($sourcePath, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Failed to open source file for media storage.');
            }

            try {
                return $targetStorage->writeStream($targetPath, $stream);
            } finally {
                fclose($stream);
            }
        }

        if ($meta->tempDisk === '' || $meta->tempPath === '') {
            throw new RuntimeException('Source file is not readable for media storage.');
        }

        $tempStorage = Storage::disk($meta->tempDisk);
        $stream = $tempStorage->readStream($meta->tempPath);

        if (is_resource($stream)) {
            try {
                return $targetStorage->writeStream($targetPath, $stream);
            } finally {
                fclose($stream);
            }
        }

        $contents = $tempStorage->get($meta->tempPath);
        if (! is_string($contents)) {
            throw new RuntimeException('Failed to read temporary upload contents for promotion.');
        }

        return $targetStorage->put($targetPath, $contents);
    }

    private function resolveSafeExtension(string $tempPath, string $originalName): string
    {
        $tempExt = strtolower(pathinfo($tempPath, PATHINFO_EXTENSION));
        if ($this->isSafeExtension($tempExt)) {
            return $tempExt;
        }

        $originalExt = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($this->isSafeExtension($originalExt)) {
            return $originalExt;
        }

        return '';
    }

    private function isSafeExtension(string $extension): bool
    {
        return $extension !== ''
            && preg_match('/^[a-z0-9]{1,10}$/', $extension) === 1
            && ! in_array($extension, self::BLOCKED_EXTENSIONS, true);
    }

    private function normalizeDirectory(string $directory): string
    {
        $normalized = trim($this->normalizePath($directory), '/');
        if ($normalized === '') {
            return 'uploads';
        }

        if (str_contains('/'.$normalized.'/', '/../')) {
            throw new InvalidArgumentException('Media target directory must not contain path traversal segments.');
        }

        return $normalized;
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $collapsed = preg_replace('#/+#', '/', $normalized);

        return is_string($collapsed) ? $collapsed : $normalized;
    }
}
