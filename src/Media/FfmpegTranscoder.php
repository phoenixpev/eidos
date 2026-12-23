<?php

declare(strict_types=1);

namespace Eidos\Forms\Media;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Contracts\TranscoderContract;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

final class FfmpegTranscoder implements TranscoderContract
{
    private const int DEFAULT_TIMEOUT_SECONDS = 600;

    /**
     * @param  (Closure(list<string>, int): array{exitCode: int, output: string, errorOutput: string})|null  $processRunner
     */
    public function __construct(
        private readonly string $ffmpegPath = 'ffmpeg',
        private readonly int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private readonly ?TempUploadRepositoryContract $ledger = null,
        private readonly ?Closure $processRunner = null,
        private readonly string $tempDirectory = 'form-builder/tmp',
    ) {}

    public function transcode(TempUpload $source, TranscodeProfile $profile): TempUpload
    {
        // Hard security invariant: NEVER transcode unscanned, scanning, quarantined, or rejected files.
        if ($source->status !== TempUploadStatus::Clean) {
            throw new InvalidArgumentException('Transcoding is permitted only on clean uploads.');
        }

        $binary = trim($this->ffmpegPath);
        if ($binary === '' || str_contains($binary, "\0")) {
            throw new RuntimeException('ffmpeg_not_configured');
        }

        $extension = $profile->resolvedExtension();
        $localInputPath = $this->createTempFile('fbffin_');
        $localOutputPath = $this->createTempFile('fbffout_', '.'.$extension);

        try {
            $this->copySourceToLocalFile($source, $localInputPath);

            $command = $this->buildCommand($binary, $localInputPath, $localOutputPath, $profile);
            $result = $this->runCommand($command);

            if ($result['exitCode'] !== 0) {
                $this->logWarning('ffmpeg transcode process failed.', [
                    'exit_code' => $result['exitCode'],
                    'source_upload_id' => $source->id,
                ]);

                throw new RuntimeException($result['exitCode'] === 124 ? 'timeout' : 'ffmpeg_failed');
            }

            clearstatcache(true, $localOutputPath);
            if (! is_file($localOutputPath)) {
                throw new RuntimeException('output_missing');
            }

            $outputSize = filesize($localOutputPath);
            if ($outputSize === false || $outputSize <= 0) {
                throw new RuntimeException('output_empty');
            }

            $sha256 = hash_file('sha256', $localOutputPath);
            if (! is_string($sha256) || strlen($sha256) !== 64) {
                throw new RuntimeException('checksum_failed');
            }

            $tenantSegment = TenantContext::pathSegment($source->tenant_id);
            $baseDir = trim(str_replace('\\', '/', $this->tempDirectory), '/');
            if ($baseDir === '') {
                $baseDir = 'form-builder/tmp';
            }

            $targetDir = $tenantSegment !== null ? "{$baseDir}/{$tenantSegment}" : $baseDir;
            $uuid = Str::uuid()->toString();
            $token = 'tmp_'.$uuid;
            $targetPath = "{$targetDir}/{$uuid}.{$extension}";

            $readStream = @fopen($localOutputPath, 'rb');
            if ($readStream === false) {
                throw new RuntimeException('output_read_failed');
            }

            try {
                $stored = Storage::disk($source->disk)->writeStream($targetPath, $readStream);
            } finally {
                if (is_resource($readStream)) {
                    fclose($readStream);
                }
            }

            if (! $stored) {
                throw new RuntimeException('storage_write_failed');
            }

            $derived = new TempUpload;
            if ($this->ledger instanceof TempUploadLedger) {
                $derived->setTable($this->ledger->tableName());
            }

            $derived->tenant_id = $source->tenant_id;
            $derived->token_hash = hash('sha256', $token);
            $derived->form_key = $source->form_key;
            $derived->field_path = $source->field_path;
            $derived->owner_key_hash = $source->owner_key_hash;
            $derived->status = TempUploadStatus::Clean;
            $derived->transport = $source->transport;
            $derived->disk = $source->disk;
            $derived->path = $targetPath;
            $derived->original_name = $source->original_name;
            $derived->client_mime = $profile->targetMime;
            $derived->detected_mime = substr($profile->targetMime, 0, 255);
            $derived->extension = substr($extension, 0, 16);
            $derived->size = $outputSize;
            $derived->checksum_sha256 = strtolower($sha256);
            $derived->variant = $profile->variant;
            $derived->derived_from_id = $source->id;
            $derived->scan_driver = 'ffmpeg';
            $derived->scan_status = ScanStatus::Clean->value;
            $derived->scan_attempts = 0;
            $derived->scanned_at = CarbonImmutable::now('UTC');
            $derived->meta = ['transcoded_from' => $source->id];
            $derived->expires_at = $source->expires_at;

            try {
                $derived->save();
            } catch (Throwable $exception) {
                try {
                    Storage::disk($source->disk)->delete($targetPath);
                } catch (Throwable) {
                    // Best-effort cleanup so failed DB writes do not orphan transcoded objects.
                }

                throw $exception;
            }

            return $derived;
        } finally {
            // All file handles are closed before deleting local temp files (Windows safety).
            if (is_file($localInputPath)) {
                @unlink($localInputPath);
            }
            if (is_file($localOutputPath)) {
                @unlink($localOutputPath);
            }
        }
    }

    /**
     * Build a strict argument-array ffmpeg command enforcing `-protocol_whitelist file`.
     *
     * @return list<string>
     */
    public function buildCommand(
        string $binary,
        string $inputPath,
        string $outputPath,
        TranscodeProfile $profile,
    ): array {
        if (str_contains($inputPath, "\0") || str_contains($outputPath, "\0")) {
            throw new InvalidArgumentException('ffmpeg file paths cannot contain NUL bytes.');
        }

        /** @var list<string> $command */
        $command = [
            $binary,
            '-y',
            '-hide_banner',
            '-loglevel',
            'error',
            '-protocol_whitelist',
            'file',
            '-i',
            $inputPath,
        ];

        if ($profile->variant === 'poster') {
            $offset = max(0.0, $profile->posterFrameSeconds ?? 1.0);
            $command[] = '-ss';
            $command[] = number_format($offset, 3, '.', '');
            $command[] = '-frames:v';
            $command[] = '1';
        }

        $skipNext = false;
        foreach ($profile->args as $arg) {
            if ($skipNext) {
                $skipNext = false;

                continue;
            }

            // Never allow caller profiles to widen protocol_whitelist past `file`.
            if (strtolower(trim($arg)) === '-protocol_whitelist') {
                $skipNext = true;

                continue;
            }

            $command[] = $arg;
        }

        $command[] = $outputPath;

        return $command;
    }

    private function copySourceToLocalFile(TempUpload $source, string $destinationPath): void
    {
        $sourceStream = Storage::disk($source->disk)->readStream($source->path);
        if (! is_resource($sourceStream)) {
            throw new RuntimeException('source_read_failed');
        }

        $destHandle = @fopen($destinationPath, 'wb');
        if ($destHandle === false) {
            fclose($sourceStream);

            throw new RuntimeException('temp_write_failed');
        }

        try {
            $copied = stream_copy_to_stream($sourceStream, $destHandle);
            if ($copied === false) {
                throw new RuntimeException('source_copy_failed');
            }

            fflush($destHandle);
        } finally {
            if (is_resource($destHandle)) {
                fclose($destHandle);
            }
            if (is_resource($sourceStream)) {
                fclose($sourceStream);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        try {
            if (IlluminateContainer::getInstance()->bound('log')) {
                Log::warning($message, $context);
            }
        } catch (Throwable) {
            // Logging failure must never mask transcode errors.
        }
    }

    /**
     * @param  list<string>  $command
     * @return array{exitCode: int, output: string, errorOutput: string}
     */
    private function runCommand(array $command): array
    {
        $timeout = max(1, $this->timeoutSeconds);

        if ($this->processRunner !== null) {
            return ($this->processRunner)($command, $timeout);
        }

        $process = new Process($command);
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return ['exitCode' => 124, 'output' => '', 'errorOutput' => 'timeout'];
        } catch (Throwable) {
            return ['exitCode' => 1, 'output' => '', 'errorOutput' => 'process_failed'];
        }

        return [
            'exitCode' => $process->getExitCode() ?? 1,
            'output' => $process->getOutput(),
            'errorOutput' => $process->getErrorOutput(),
        ];
    }

    private function createTempFile(string $prefix, string $suffix = ''): string
    {
        $base = tempnam(sys_get_temp_dir(), $prefix);
        if ($base === false) {
            throw new RuntimeException('temp_allocation_failed');
        }

        if ($suffix === '') {
            return $base;
        }

        $target = $base.$suffix;
        @unlink($base);

        return $target;
    }
}
