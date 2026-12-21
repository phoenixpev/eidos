<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use InvalidArgumentException;

final class ClamdClient
{
    private const ENGINE = 'clamav';

    private const MAX_CHUNK_BYTES = 16_777_216;

    private const MAX_RESPONSE_BYTES = 65_536;

    private const RESPONSE_CHUNK_BYTES = 4_096;

    private const MAX_VERSION_LENGTH = 128;

    private readonly string $socket;

    /** @var int<1, 16777216> */
    private readonly int $chunkBytes;

    public function __construct(
        string $socket = 'unix:///var/run/clamav/clamd.ctl',
        private readonly int $connectTimeoutSeconds = 2,
        private readonly int $readTimeoutSeconds = 60,
        int $chunkBytes = 65_536,
        private readonly int $streamMaxLength = 104_857_600,
    ) {
        $hasControlChars = preg_match('/[\x00-\x1f\x7f]/', $socket) === 1;
        $normalizedSocket = trim($socket);
        if (
            $hasControlChars
            || $normalizedSocket === ''
            || preg_match('/\A(unix|tcp):\/\/.+\z/', $normalizedSocket) !== 1
        ) {
            throw new InvalidArgumentException('Clamd socket must be a valid unix:// or tcp:// URI.');
        }

        if ($this->connectTimeoutSeconds < 1) {
            throw new InvalidArgumentException('Clamd connect timeout must be at least 1 second.');
        }

        if ($this->readTimeoutSeconds < 1) {
            throw new InvalidArgumentException('Clamd read timeout must be at least 1 second.');
        }

        if ($chunkBytes < 1 || $chunkBytes > self::MAX_CHUNK_BYTES) {
            throw new InvalidArgumentException(
                'Clamd chunk_bytes must be between 1 and '.self::MAX_CHUNK_BYTES.'.',
            );
        }

        if ($this->streamMaxLength < 1) {
            throw new InvalidArgumentException('Clamd stream_max_length must be at least 1 byte.');
        }

        $this->socket = $normalizedSocket;
        $this->chunkBytes = $chunkBytes;
    }

    public function streamMaxLength(): int
    {
        return $this->streamMaxLength;
    }

    public function scanFile(string $path): ScanResult
    {
        if ($path === '' || str_contains($path, "\0") || ! is_file($path)) {
            return ScanResult::error('read_failed', engine: self::ENGINE);
        }

        $size = $this->safeFilesize($path);
        if ($size === false) {
            return ScanResult::error('read_failed', engine: self::ENGINE);
        }

        if ($size > $this->streamMaxLength) {
            return ScanResult::unscannable('size_limit', engine: self::ENGINE);
        }

        $handle = $this->safeFopen($path, 'rb');
        if (! is_resource($handle)) {
            return ScanResult::error('read_failed', engine: self::ENGINE);
        }

        try {
            return $this->scanStream($handle, $size);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Stream a readable resource to clamd using INSTREAM framing without buffering the full payload.
     */
    public function scanStream(mixed $source, int $targetSize): ScanResult
    {
        if ($targetSize < 0) {
            return ScanResult::error('invalid_size', engine: self::ENGINE);
        }

        if ($targetSize > $this->streamMaxLength) {
            return ScanResult::unscannable('size_limit', engine: self::ENGINE);
        }

        if (! is_resource($source)) {
            return ScanResult::error('invalid_stream', engine: self::ENGINE);
        }

        $connection = $this->connect();
        $socket = $connection['socket'];
        if (! is_resource($socket)) {
            return ScanResult::error($connection['reason'] ?? 'connection_error', engine: self::ENGINE);
        }

        $deadline = microtime(true) + $this->readTimeoutSeconds;

        try {
            $writeStatus = $this->writeAll($socket, "zINSTREAM\0", $deadline);
            if ($writeStatus !== 'ok') {
                return $this->handleWriteFailure($socket, $writeStatus, $deadline);
            }

            $totalSent = 0;

            while (true) {
                if (microtime(true) >= $deadline) {
                    return ScanResult::error('timeout', engine: self::ENGINE);
                }

                $chunk = $this->safeFread($source, $this->chunkBytes);
                if ($chunk === false) {
                    return ScanResult::error('read_failed', engine: self::ENGINE);
                }

                if ($chunk === '') {
                    if (feof($source)) {
                        break;
                    }

                    return ScanResult::error('read_failed', engine: self::ENGINE);
                }

                $chunkLength = strlen($chunk);
                if ($chunkLength > $this->streamMaxLength - $totalSent) {
                    return ScanResult::unscannable('size_limit', engine: self::ENGINE);
                }

                $frame = pack('N', $chunkLength).$chunk;
                $writeStatus = $this->writeAll($socket, $frame, $deadline);
                if ($writeStatus !== 'ok') {
                    return $this->handleWriteFailure($socket, $writeStatus, $deadline);
                }

                $totalSent += $chunkLength;
            }

            if ($totalSent !== $targetSize) {
                return ScanResult::error('truncated_read', engine: self::ENGINE);
            }

            $terminatorStatus = $this->writeAll($socket, pack('N', 0), $deadline);
            if ($terminatorStatus !== 'ok') {
                return $this->handleWriteFailure($socket, $terminatorStatus, $deadline);
            }

            $reply = $this->readResponse($socket, $deadline);
            if ($reply['reason'] !== null) {
                return ScanResult::error($reply['reason'], engine: self::ENGINE);
            }

            return $this->parseScanResponse($reply['response']);
        } finally {
            fclose($socket);
        }
    }

    public function ping(): bool
    {
        $reply = $this->sendSimpleCommand("zPING\0");

        if ($reply['reason'] !== null) {
            return false;
        }

        return trim($reply['response'], "\0\r\n ") === 'PONG';
    }

    public function version(): ?string
    {
        $reply = $this->sendSimpleCommand("zVERSION\0");

        if ($reply['reason'] !== null) {
            return null;
        }

        return $this->sanitizeVersion($reply['response']);
    }

    public function health(): ScannerHealth
    {
        $startedAt = hrtime(true);
        $reply = $this->sendSimpleCommand("zPING\0");
        $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        if ($reply['reason'] !== null) {
            return ScannerHealth::unhealthy(
                driver: self::ENGINE,
                reason: $reply['reason'],
                latencyMs: $latencyMs,
            );
        }

        if (trim($reply['response'], "\0\r\n ") !== 'PONG') {
            return ScannerHealth::unhealthy(
                driver: self::ENGINE,
                reason: 'invalid_response',
                latencyMs: $latencyMs,
            );
        }

        return ScannerHealth::healthy(
            driver: self::ENGINE,
            engineVersion: $this->version(),
            latencyMs: $latencyMs,
        );
    }

    /**
     * @return array{response: string, reason: ?string}
     */
    private function sendSimpleCommand(string $command): array
    {
        $connection = $this->connect();
        $socket = $connection['socket'];
        if (! is_resource($socket)) {
            return ['response' => '', 'reason' => $connection['reason'] ?? 'connection_error'];
        }

        $deadline = microtime(true) + $this->readTimeoutSeconds;

        try {
            $writeStatus = $this->writeAll($socket, $command, $deadline);
            if ($writeStatus !== 'ok') {
                return ['response' => '', 'reason' => $writeStatus];
            }

            return $this->readResponse($socket, $deadline);
        } finally {
            fclose($socket);
        }
    }

    /**
     * @return array{socket: resource|null, reason: ?string}
     */
    private function connect(): array
    {
        $errno = 0;
        $errstr = '';

        set_error_handler(static fn (): bool => true);

        try {
            $socket = stream_socket_client(
                $this->socket,
                $errno,
                $errstr,
                (float) $this->connectTimeoutSeconds,
                STREAM_CLIENT_CONNECT,
            );
        } finally {
            restore_error_handler();
        }

        if (! is_resource($socket)) {
            return [
                'socket' => null,
                'reason' => $this->classifyConnectError($errno, $errstr),
            ];
        }

        stream_set_blocking($socket, true);
        if (! stream_set_timeout($socket, $this->readTimeoutSeconds, 0)) {
            fclose($socket);

            return [
                'socket' => null,
                'reason' => 'connection_error',
            ];
        }

        return ['socket' => $socket, 'reason' => null];
    }

    private function classifyConnectError(?int $errno, ?string $errstr): string
    {
        $code = $errno ?? 0;
        $message = $errstr ?? '';

        if (stripos($message, 'timed out') !== false || in_array($code, [60, 110, 10060], true)) {
            return 'timeout';
        }

        if (
            in_array($code, [2, 61, 111, 10061], true)
            || stripos($message, 'refused') !== false
            || stripos($message, 'no such file') !== false
            || stripos($message, 'cannot connect') !== false
            || stripos($message, 'connection failed') !== false
        ) {
            return 'connection_refused';
        }

        return 'connection_error';
    }

    /**
     * @param  resource  $socket
     */
    private function handleWriteFailure(mixed $socket, string $writeStatus, float $deadline): ScanResult
    {
        if ($writeStatus === 'timeout') {
            return ScanResult::error('timeout', engine: self::ENGINE);
        }

        // clamd may send INSTREAM size limit / FOUND errors and close before the client finishes streaming.
        $pending = $this->readResponse($socket, $deadline);
        if ($pending['reason'] === null) {
            return $this->parseScanResponse($pending['response']);
        }

        return ScanResult::error('write_failed', engine: self::ENGINE);
    }

    /**
     * @param  resource  $socket
     */
    private function writeAll(mixed $socket, string $data, float $deadline): string
    {
        $length = strlen($data);
        $written = 0;

        while ($written < $length) {
            if (! $this->applyRemainingTimeout($socket, $deadline)) {
                return 'timeout';
            }

            $payload = $written === 0 ? $data : substr($data, $written);
            $bytes = $this->safeFwrite($socket, $payload);
            $meta = stream_get_meta_data($socket);

            if ($meta['timed_out']) {
                return 'timeout';
            }

            if ($bytes === false || $bytes === 0) {
                return 'write_failed';
            }

            $written += $bytes;
        }

        return 'ok';
    }

    /**
     * @param  resource  $socket
     * @return array{response: string, reason: ?string}
     */
    private function readResponse(mixed $socket, float $deadline): array
    {
        $buffer = '';
        $terminatedByNull = false;

        while (true) {
            if (! $this->applyRemainingTimeout($socket, $deadline)) {
                return ['response' => '', 'reason' => 'timeout'];
            }

            $chunk = $this->safeFread($socket, self::RESPONSE_CHUNK_BYTES);
            $meta = stream_get_meta_data($socket);

            if ($meta['timed_out']) {
                return ['response' => '', 'reason' => 'timeout'];
            }

            if ($chunk === false) {
                return ['response' => '', 'reason' => 'read_failed'];
            }

            if ($chunk === '') {
                if ($meta['eof'] || feof($socket)) {
                    break;
                }

                return ['response' => '', 'reason' => 'read_failed'];
            }

            $nullPos = strpos($chunk, "\0");
            if ($nullPos !== false) {
                $buffer .= substr($chunk, 0, $nullPos);
                $terminatedByNull = true;

                break;
            }

            $buffer .= $chunk;

            if (strlen($buffer) > self::MAX_RESPONSE_BYTES) {
                return ['response' => '', 'reason' => 'invalid_response'];
            }
        }

        if (strlen($buffer) > self::MAX_RESPONSE_BYTES) {
            return ['response' => '', 'reason' => 'invalid_response'];
        }

        if ($buffer === '') {
            return ['response' => '', 'reason' => 'empty_response'];
        }

        if (! $terminatedByNull) {
            return ['response' => '', 'reason' => 'truncated_response'];
        }

        return ['response' => $buffer, 'reason' => null];
    }

    private function parseScanResponse(string $raw): ScanResult
    {
        $normalized = trim($raw, "\0\r\n ");
        if ($normalized === '') {
            return ScanResult::error('empty_response', engine: self::ENGINE);
        }

        if ($normalized === 'stream: OK') {
            return ScanResult::clean(engine: self::ENGINE);
        }

        if (preg_match('/^stream:\s+([^\x00-\x1f\x7f]+?)\s+FOUND$/', $normalized, $matches) === 1) {
            $signature = trim($matches[1]);
            if ($signature === '') {
                return ScanResult::error('invalid_response', engine: self::ENGINE);
            }

            return ScanResult::infected([$signature], engine: self::ENGINE);
        }

        if (
            stripos($normalized, 'INSTREAM size limit exceeded') !== false
            && str_ends_with($normalized, 'ERROR')
        ) {
            return ScanResult::unscannable('size_limit', engine: self::ENGINE);
        }

        if (stripos($normalized, 'TIMED OUT') !== false) {
            return ScanResult::error('timeout', engine: self::ENGINE);
        }

        if (str_ends_with($normalized, 'ERROR')) {
            return ScanResult::error('scanner_error', engine: self::ENGINE);
        }

        return ScanResult::error('invalid_response', engine: self::ENGINE);
    }

    private function sanitizeVersion(string $raw): ?string
    {
        $trimmed = trim($raw, "\0\r\n ");
        $clean = preg_replace('/[\x00-\x1f\x7f]/', '', $trimmed);
        if ($clean === null || $clean === '') {
            return null;
        }

        return substr($clean, 0, self::MAX_VERSION_LENGTH);
    }

    /**
     * @param  resource  $socket
     */
    private function applyRemainingTimeout(mixed $socket, float $deadline): bool
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0.0) {
            return false;
        }

        $seconds = max(0, (int) floor($remaining));
        $microseconds = max(0, (int) (($remaining - $seconds) * 1_000_000));
        if ($seconds === 0 && $microseconds === 0) {
            $microseconds = 1;
        }

        return stream_set_timeout($socket, $seconds, $microseconds);
    }

    private function safeFilesize(string $path): int|false
    {
        set_error_handler(static fn (): bool => true);

        try {
            return filesize($path);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return resource|false
     */
    private function safeFopen(string $path, string $mode): mixed
    {
        set_error_handler(static fn (): bool => true);

        try {
            return fopen($path, $mode);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param  resource  $stream
     * @param  int<1, max>  $length
     */
    private function safeFread(mixed $stream, int $length): string|false
    {
        set_error_handler(static fn (): bool => true);

        try {
            return fread($stream, $length);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param  resource  $stream
     */
    private function safeFwrite(mixed $stream, string $data): int|false
    {
        set_error_handler(static fn (): bool => true);

        try {
            return fwrite($stream, $data);
        } finally {
            restore_error_handler();
        }
    }
}
