<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use Eidos\Forms\Contracts\FileScannerContract;
use Illuminate\Support\Manager;

final class FileScannerManager extends Manager
{
    private const DEFAULT_CLAMAV_SOCKET = 'unix:///var/run/clamav/clamd.ctl';

    private const DEFAULT_CONNECT_TIMEOUT_SECONDS = 2;

    private const DEFAULT_READ_TIMEOUT_SECONDS = 60;

    private const DEFAULT_CHUNK_BYTES = 65_536;

    private const DEFAULT_STREAM_MAX_LENGTH = 104_857_600;

    private ?FakeFileScanner $fakeInstance = null;

    private bool $faking = false;

    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.file_scanning.driver', 'clamav');

        return is_string($driver) && $driver !== '' ? $driver : 'clamav';
    }

    /**
     * @param  string|null  $driver
     */
    public function driver($driver = null): FileScannerContract
    {
        if ($this->faking && $this->fakeInstance !== null) {
            return $this->fakeInstance;
        }

        /** @var FileScannerContract $resolved */
        $resolved = parent::driver($driver);

        return $resolved;
    }

    public function fake(?FakeFileScanner $scanner = null): FakeFileScanner
    {
        $fake = $scanner ?? new FakeFileScanner;
        $this->fakeInstance = $fake;
        $this->faking = true;
        $this->drivers['fake'] = $fake;

        return $fake;
    }

    public function isFaking(): bool
    {
        return $this->faking;
    }

    public function clearFake(): void
    {
        $this->faking = false;
        $this->fakeInstance?->reset();
        $this->fakeInstance = null;
        $this->forgetDrivers();
    }

    public function createClamavDriver(): FileScannerContract
    {
        $rawConfig = $this->config->get('form-builder.file_scanning.drivers.clamav', []);
        /** @var array<string, mixed> $clamav */
        $clamav = is_array($rawConfig) ? $rawConfig : [];

        $socket = $this->nonEmptyString(
            $clamav['socket'] ?? null,
            self::DEFAULT_CLAMAV_SOCKET,
        );
        $connectTimeout = $this->positiveInt(
            $clamav['connect_timeout_seconds'] ?? null,
            self::DEFAULT_CONNECT_TIMEOUT_SECONDS,
        );
        $readTimeout = $this->positiveInt(
            $clamav['read_timeout_seconds'] ?? null,
            self::DEFAULT_READ_TIMEOUT_SECONDS,
        );
        $chunkBytes = $this->positiveInt(
            $clamav['chunk_bytes'] ?? null,
            self::DEFAULT_CHUNK_BYTES,
        );
        $streamMaxLength = $this->positiveInt(
            $clamav['stream_max_length'] ?? null,
            self::DEFAULT_STREAM_MAX_LENGTH,
        );

        return new ClamAvFileScanner(
            new ClamdClient(
                socket: $socket,
                connectTimeoutSeconds: $connectTimeout,
                readTimeoutSeconds: $readTimeout,
                chunkBytes: $chunkBytes,
                streamMaxLength: $streamMaxLength,
            ),
        );
    }

    public function createNullDriver(): FileScannerContract
    {
        return new NullFileScanner;
    }

    public function createFakeDriver(): FileScannerContract
    {
        return new FakeFileScanner;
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

    private function nonEmptyString(mixed $value, string $default): string
    {
        if (! is_string($value)) {
            return $default;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : $default;
    }
}
