<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Scanning\FileScannerManager;
use Eidos\Forms\Scanning\ScanTarget;
use finfo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class ScanObjectCommand extends Command
{
    private const int STREAM_CHUNK_BYTES = 65_536;

    protected $signature = 'form-builder:scan
        {disk : Filesystem disk containing the object}
        {path : Object path on the disk}
        {--driver= : Override the configured scanner driver}';

    protected $description = 'Run an ad-hoc malware scan on an arbitrary stored object';

    public function handle(FileScannerManager $scanners): int
    {
        $rawDisk = $this->argument('disk');
        $rawPath = $this->argument('path');
        $rawDriver = $this->option('driver');

        $disk = is_string($rawDisk) ? trim($rawDisk) : '';
        $path = is_string($rawPath) ? str_replace('\\', '/', trim($rawPath)) : '';
        $driver = is_string($rawDriver) && trim($rawDriver) !== '' ? trim($rawDriver) : null;

        if ($disk === '' || str_contains($disk, "\0")) {
            $this->error('A valid filesystem disk name is required.');

            return self::FAILURE;
        }

        if ($path === '' || str_contains($path, "\0") || str_contains('/'.$path.'/', '/../')) {
            $this->error('A valid object path without traversal segments is required.');

            return self::FAILURE;
        }

        try {
            $storage = Storage::disk($disk);
            if (! $storage->exists($path)) {
                $this->error("Object [{$path}] was not found on disk [{$disk}].");

                return self::FAILURE;
            }

            $size = $storage->size($path);
            $stream = $storage->readStream($path);
            if (! is_resource($stream)) {
                $this->error('Unable to open read stream for the target object.');

                return self::FAILURE;
            }

            $hashContext = hash_init('sha256');
            $header = '';
            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, self::STREAM_CHUNK_BYTES);
                    if ($chunk === false) {
                        $this->error('Failed while reading target object.');

                        return self::FAILURE;
                    }

                    if ($chunk === '') {
                        if (feof($stream)) {
                            break;
                        }

                        continue;
                    }

                    if (strlen($header) < 4_096) {
                        $header .= substr($chunk, 0, 4_096 - strlen($header));
                    }

                    hash_update($hashContext, $chunk);
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $sha256 = strtolower(hash_final($hashContext));
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detected = $header !== '' ? $finfo->buffer($header) : 'application/octet-stream';
            $mime = is_string($detected) && trim($detected) !== '' ? strtolower(trim($detected)) : 'application/octet-stream';

            $scanner = $scanners->driver($driver);
            $target = new ScanTarget(
                disk: $disk,
                path: $path,
                size: max(0, $size),
                sha256: $sha256,
                mime: $mime,
            );

            $result = $scanner->scan($target);
        } catch (Throwable $exception) {
            $this->error('Scan failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->line('Driver: '.($result->engine ?? $scanner->name()));
        $this->line('Version: '.($result->engineVersion ?? 'unknown'));
        $this->line('Status: '.$result->status->value);
        $this->line('Size (bytes): '.max(0, $size));
        $this->line('SHA-256: '.$sha256);

        if ($result->signatures !== []) {
            $this->line('Signatures: '.implode(', ', $result->signatures));
        }

        if ($result->reason !== null && $result->reason !== '') {
            $this->line('Reason: '.$result->reason);
        }

        return match ($result->status) {
            ScanStatus::Clean => $this->reportClean(),
            ScanStatus::Skipped => $this->reportSkipped(),
            ScanStatus::Infected => $this->reportInfected(),
            ScanStatus::Error => $this->reportError(),
            ScanStatus::Unscannable => $this->reportUnscannable(),
        };
    }

    private function reportClean(): int
    {
        $this->info('Result: clean');

        return self::SUCCESS;
    }

    private function reportSkipped(): int
    {
        $this->warn('Result: skipped (object was not scanned)');

        return self::SUCCESS;
    }

    private function reportInfected(): int
    {
        $this->error('Result: infected');

        return self::FAILURE;
    }

    private function reportError(): int
    {
        $this->error('Result: error');

        return self::FAILURE;
    }

    private function reportUnscannable(): int
    {
        $this->warn('Result: unscannable');

        return self::FAILURE;
    }
}
