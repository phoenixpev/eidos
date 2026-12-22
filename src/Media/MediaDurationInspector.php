<?php

declare(strict_types=1);

namespace Eidos\Forms\Media;

use Closure;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

final class MediaDurationInspector
{
    private const int DEFAULT_TIMEOUT_SECONDS = 10;

    private const float DEFAULT_TOLERANCE_SECONDS = 1.0;

    private const float SIZE_CEILING_MULTIPLIER = 1.25;

    /**
     * @param  (Closure(list<string>, int): array{exitCode: int, output: string, errorOutput: string})|null  $processRunner
     */
    public function __construct(
        private readonly ?string $ffprobePath = null,
        private readonly float $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        private readonly int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private readonly ?Closure $processRunner = null,
    ) {}

    /**
     * Compute the conservative byte-size ceiling when ffprobe is unavailable:
     * `maxDurationSeconds * (bitsPerSecond / 8) * 1.25`.
     */
    public static function maxBytesForDuration(int $maxDurationSeconds, int $bitsPerSecond): int
    {
        if ($maxDurationSeconds <= 0 || $bitsPerSecond <= 0) {
            return 0;
        }

        return (int) ceil(($bitsPerSecond / 8.0) * $maxDurationSeconds * self::SIZE_CEILING_MULTIPLIER);
    }

    /**
     * Probe media duration via ffprobe argument array (`-protocol_whitelist file`, never a shell string),
     * falling back to a size ceiling check when ffprobe is unavailable.
     *
     * @return array{
     *     durationSeconds: float|null,
     *     method: 'ffprobe'|'size_ceiling'|'unavailable',
     *     exceeded: bool,
     *     maxAllowedBytes: int|null,
     * }
     */
    public function inspect(
        string $filePath,
        ?int $maxDurationSeconds = null,
        ?int $bitsPerSecond = null,
        ?int $fileSizeBytes = null,
    ): array {
        $probedDuration = $this->probeDuration($filePath);
        if ($probedDuration !== null) {
            $exceeded = $maxDurationSeconds !== null
                && $maxDurationSeconds > 0
                && $probedDuration > ($maxDurationSeconds + max(0.0, $this->toleranceSeconds));

            return [
                'durationSeconds' => $probedDuration,
                'method' => 'ffprobe',
                'exceeded' => $exceeded,
                'maxAllowedBytes' => null,
            ];
        }

        if ($maxDurationSeconds !== null && $maxDurationSeconds > 0 && $bitsPerSecond !== null && $bitsPerSecond > 0) {
            $ceiling = self::maxBytesForDuration($maxDurationSeconds, $bitsPerSecond);
            $actualSize = $fileSizeBytes;
            if ($actualSize === null && is_file($filePath)) {
                $measured = @filesize($filePath);
                $actualSize = is_int($measured) ? $measured : null;
            }

            return [
                'durationSeconds' => null,
                'method' => 'size_ceiling',
                'exceeded' => $actualSize !== null && $actualSize > $ceiling,
                'maxAllowedBytes' => $ceiling,
            ];
        }

        return [
            'durationSeconds' => null,
            'method' => 'unavailable',
            'exceeded' => false,
            'maxAllowedBytes' => null,
        ];
    }

    public function probeDuration(string $filePath): ?float
    {
        $binary = $this->ffprobePath !== null ? trim($this->ffprobePath) : '';
        if ($binary === '' || str_contains($binary, "\0")) {
            return null;
        }

        if (
            $filePath === ''
            || str_contains($filePath, "\0")
            || str_starts_with($filePath, '-')
            || preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:\/\//', $filePath) === 1
        ) {
            return null;
        }

        if ($this->processRunner === null && ! is_file($filePath)) {
            return null;
        }

        // Strict argument array with -protocol_whitelist file (never a shell command string).
        /** @var list<string> $command */
        $command = [
            $binary,
            '-v',
            'error',
            '-protocol_whitelist',
            'file',
            '-show_entries',
            'format=duration',
            '-of',
            'json',
            $filePath,
        ];

        try {
            $result = $this->runCommand($command);
        } catch (Throwable) {
            return null;
        }

        if ($result['exitCode'] !== 0 || trim($result['output']) === '') {
            return null;
        }

        $decoded = json_decode($result['output'], true);
        if (! is_array($decoded) || ! is_array($decoded['format'] ?? null)) {
            return null;
        }

        $rawDuration = $decoded['format']['duration'] ?? null;
        if (! is_int($rawDuration) && ! is_float($rawDuration) && ! is_numeric($rawDuration)) {
            return null;
        }

        $duration = (float) $rawDuration;
        if (! is_finite($duration) || $duration < 0.0) {
            return null;
        }

        return $duration;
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
        }

        return [
            'exitCode' => $process->getExitCode() ?? 1,
            'output' => $process->getOutput(),
            'errorOutput' => $process->getErrorOutput(),
        ];
    }
}
