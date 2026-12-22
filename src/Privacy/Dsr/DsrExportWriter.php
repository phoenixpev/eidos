<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Builds portable DSR export ZIP archives using PHP's built-in `ZipArchive`.
 *
 * When encryption is enabled, strictly mandates `ZipArchive::EM_AES_256` and
 * fails closed if AES-256 encryption is unavailable — legacy ZipCrypto is forbidden.
 */
final class DsrExportWriter
{
    private readonly ZipArchive $zip;

    private readonly string $tempPath;

    /** @var list<string> */
    private array $tempEntryPaths = [];

    private readonly ?string $password;

    private bool $closed = false;

    private int $entryCount = 0;

    public function __construct(
        private readonly bool $encrypt = true,
        ?string $password = null,
    ) {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ext-zip (ZipArchive) is required to build DSR export packages.');
        }

        if ($this->encrypt && ! defined('ZipArchive::EM_AES_256')) {
            throw new InvalidPrivacyStateException(
                'AES-256 ZIP encryption (ZipArchive::EM_AES_256) is unavailable; refusing to fall back to insecure ZipCrypto.',
                'export_encryption_unavailable',
                500,
            );
        }

        $tmp = tempnam(sys_get_temp_dir(), 'fb_dsr_');
        if ($tmp === false) {
            throw new RuntimeException('Unable to allocate temporary file for DSR export archive.');
        }

        $this->tempPath = $tmp;
        $this->zip = new ZipArchive;

        $opened = $this->zip->open($this->tempPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($opened !== true) {
            @unlink($this->tempPath);
            throw new RuntimeException("Unable to open DSR export ZIP archive (code: {$opened}).");
        }

        if ($this->encrypt) {
            $generated = $password !== null && $password !== ''
                ? $password
                : rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
            $this->password = $generated;
            if (! $this->zip->setPassword($this->password)) {
                $this->abort();
                throw new RuntimeException('Unable to configure AES-256 password on DSR export archive.');
            }
        } else {
            $this->password = null;
        }
    }

    public function __destruct()
    {
        if (! $this->closed) {
            $this->abort();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function addJson(string $archivePath, array $data): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->addString($archivePath, $json."\n");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function addRecord(string $directory, string $filename, array $data): void
    {
        $dir = trim(str_replace('\\', '/', $directory), '/');
        $file = ltrim(str_replace('\\', '/', $filename), '/');
        $this->addJson($dir === '' ? $file : "{$dir}/{$file}", $data);
    }

    public function addString(string $archivePath, string $contents): void
    {
        $safePath = $this->sanitizeArchivePath($archivePath);
        if (! $this->zip->addFromString($safePath, $contents)) {
            $this->abort();
            throw new RuntimeException("Failed to add entry [{$safePath}] to DSR export archive.");
        }

        $this->applyEncryption($safePath);
        $this->entryCount++;
    }

    public function addFileFromDisk(string $disk, string $sourcePath, string $archivePath): bool
    {
        $safePath = $this->sanitizeArchivePath($archivePath);
        $storage = Storage::disk($disk);
        if (! $storage->exists($sourcePath)) {
            return false;
        }

        $sourceStream = $storage->readStream($sourcePath);
        if (! is_resource($sourceStream)) {
            return false;
        }

        try {
            $tmpFile = tempnam(sys_get_temp_dir(), 'fb_dsr_entry_');
            if ($tmpFile === false) {
                $this->abort();
                throw new RuntimeException('Unable to allocate temporary file for DSR export entry.');
            }
            $this->tempEntryPaths[] = $tmpFile;

            $targetStream = fopen($tmpFile, 'wb');
            if ($targetStream === false) {
                $this->abort();
                throw new RuntimeException('Unable to open temporary file for DSR export entry.');
            }

            try {
                $copied = stream_copy_to_stream($sourceStream, $targetStream);
                if ($copied === false) {
                    $this->abort();
                    throw new RuntimeException("Failed to stream file into DSR export entry [{$safePath}].");
                }
            } finally {
                fclose($targetStream);
            }

            if (! $this->zip->addFile($tmpFile, $safePath)) {
                $this->abort();
                throw new RuntimeException("Failed to add file entry [{$safePath}] to DSR export archive.");
            }

            $this->applyEncryption($safePath);
            $this->entryCount++;

            return true;
        } finally {
            fclose($sourceStream);
        }
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function isEncrypted(): bool
    {
        return $this->encrypt;
    }

    public function entryCount(): int
    {
        return $this->entryCount;
    }

    /**
     * Finalize the ZIP archive, stream it to the configured private disk, and clean up the temp file.
     *
     * @return array{path: string, size: int, password: string|null, files: int, encrypted: bool}
     */
    public function finish(string $disk, string $targetPath): array
    {
        $safeTarget = $this->sanitizeArchivePath($targetPath);

        try {
            if (! $this->zip->close()) {
                throw new RuntimeException('Failed to finalize DSR export ZIP archive.');
            }
            $this->closed = true;

            $size = is_file($this->tempPath) ? (int) filesize($this->tempPath) : 0;
            $stream = fopen($this->tempPath, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Failed to open finalized DSR export ZIP archive for streaming.');
            }

            try {
                $stored = Storage::disk($disk)->writeStream($safeTarget, $stream);
                if (! $stored) {
                    throw new RuntimeException("Failed to store DSR export archive on disk [{$disk}].");
                }
            } finally {
                fclose($stream);
            }

            return [
                'path' => $safeTarget,
                'size' => $size,
                'password' => $this->password,
                'files' => $this->entryCount,
                'encrypted' => $this->encrypt,
            ];
        } finally {
            $this->cleanupTempFiles();
        }
    }

    public function abort(): void
    {
        if (! $this->closed) {
            @$this->zip->close();
            $this->closed = true;
        }

        $this->cleanupTempFiles();
    }

    private function cleanupTempFiles(): void
    {
        if (is_file($this->tempPath)) {
            @unlink($this->tempPath);
        }

        foreach ($this->tempEntryPaths as $entryPath) {
            if (is_file($entryPath)) {
                @unlink($entryPath);
            }
        }

        $this->tempEntryPaths = [];
    }

    private function applyEncryption(string $safePath): void
    {
        if (! $this->encrypt) {
            return;
        }

        if (! $this->zip->setEncryptionName($safePath, ZipArchive::EM_AES_256, $this->password)) {
            $this->abort();
            throw new InvalidPrivacyStateException(
                "Failed to apply AES-256 encryption to DSR export entry [{$safePath}].",
                'export_encryption_unavailable',
                500,
            );
        }
    }

    private function sanitizeArchivePath(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new InvalidArgumentException('DSR export archive path must not contain null bytes.');
        }

        $normalized = str_replace('\\', '/', trim($path));
        $normalized = ltrim($normalized, '/');

        if ($normalized === '') {
            throw new InvalidArgumentException('DSR export archive path must not be empty.');
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException("DSR export archive path [{$path}] contains an invalid segment.");
            }
        }

        return $normalized;
    }
}
