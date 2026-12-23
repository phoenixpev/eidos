<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use Eidos\Forms\Contracts\FileScannerContract;
use Illuminate\Support\Manager;
use InvalidArgumentException;

final class FileScannerManager extends Manager
{
    private const DEFAULT_CLAMAV_SOCKET = 'unix:///var/run/clamav/clamd.ctl';

    private const DEFAULT_CONNECT_TIMEOUT_SECONDS = 2;

    private const DEFAULT_READ_TIMEOUT_SECONDS = 25;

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

    /**
     * Resolve a scanner driver applying an effective read timeout override for clamav.
     */
    public function driverWithTimeout(?string $driver, int $readTimeoutSeconds): FileScannerContract
    {
        if ($this->faking && $this->fakeInstance !== null) {
            return $this->fakeInstance;
        }

        $effectiveDriver = $driver !== null && trim($driver) !== ''
            ? trim($driver)
            : $this->getDefaultDriver();

        if (strtolower($effectiveDriver) !== 'clamav' || array_key_exists($effectiveDriver, $this->customCreators)) {
            return $this->driver($effectiveDriver);
        }

        $normalizedTimeout = max(1, $readTimeoutSeconds);
        $configured = $this->clamavConfig();

        if ($normalizedTimeout === $configured['read_timeout_seconds']) {
            return $this->driver($effectiveDriver);
        }

        return $this->buildClamavDriver($normalizedTimeout);
    }

    public function clamavConnectTimeoutSeconds(): int
    {
        return $this->clamavConfig()['connect_timeout_seconds'];
    }

    public function effectiveClamavReadTimeoutSeconds(int $policyTimeoutSeconds): int
    {
        $configuredReadTimeout = $this->clamavConfig()['read_timeout_seconds'];

        return max(1, min($configuredReadTimeout, max(1, $policyTimeoutSeconds)));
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
        return $this->buildClamavDriver();
    }

    public function createVirustotalDriver(): FileScannerContract
    {
        $rawConfig = $this->config->get('form-builder.file_scanning.drivers.virustotal', []);
        /** @var array<string, mixed> $vt */
        $vt = is_array($rawConfig) ? $rawConfig : [];

        $rawKey = $vt['key'] ?? null;
        $apiKey = is_string($rawKey) && trim($rawKey) !== '' ? trim($rawKey) : null;

        return new VirusTotalFileScanner(
            apiKey: $apiKey,
            baseUrl: $this->nonEmptyString($vt['base_url'] ?? null, 'https://www.virustotal.com/api/v3'),
            uploadUnknown: array_key_exists('upload_unknown', $vt) ? (bool) $vt['upload_unknown'] : false,
            maliciousThreshold: $this->positiveInt($vt['malicious_threshold'] ?? null, 1),
            timeoutSeconds: $this->positiveInt($vt['timeout_seconds'] ?? null, 15),
            connectTimeoutSeconds: $this->positiveInt($vt['connect_timeout_seconds'] ?? null, 3),
            maxUploadBytes: $this->positiveInt($vt['max_upload_bytes'] ?? null, 33_554_432),
        );
    }

    public function createStackDriver(): FileScannerContract
    {
        $rawConfig = $this->config->get('form-builder.file_scanning.drivers.stack', []);
        /** @var array<string, mixed> $stack */
        $stack = is_array($rawConfig) ? $rawConfig : [];

        $rawDrivers = $stack['drivers'] ?? ['clamav'];
        if (! is_array($rawDrivers) || $rawDrivers === []) {
            throw new InvalidArgumentException('Stack file scanner requires at least one configured driver.');
        }

        /** @var list<FileScannerContract> $scanners */
        $scanners = [];
        foreach ($rawDrivers as $entry) {
            if (! is_string($entry) || trim($entry) === '') {
                continue;
            }

            $name = trim($entry);
            if (strtolower($name) === 'stack') {
                throw new InvalidArgumentException('Stack file scanner cannot recursively reference the stack driver.');
            }

            $scanners[] = $this->driver($name);
        }

        if ($scanners === []) {
            throw new InvalidArgumentException('Stack file scanner requires at least one configured driver.');
        }

        $strategy = $this->nonEmptyString($stack['strategy'] ?? null, 'any_infected');

        return new StackFileScanner(
            scanners: $scanners,
            strategy: $strategy,
        );
    }

    private function buildClamavDriver(?int $readTimeoutOverride = null): FileScannerContract
    {
        $clamav = $this->clamavConfig();
        $readTimeout = $readTimeoutOverride !== null ? max(1, $readTimeoutOverride) : $clamav['read_timeout_seconds'];

        return new ClamAvFileScanner(
            new ClamdClient(
                socket: $clamav['socket'],
                connectTimeoutSeconds: $clamav['connect_timeout_seconds'],
                readTimeoutSeconds: $readTimeout,
                chunkBytes: $clamav['chunk_bytes'],
                streamMaxLength: $clamav['stream_max_length'],
            ),
        );
    }

    /**
     * @return array{
     *     socket: string,
     *     connect_timeout_seconds: int,
     *     read_timeout_seconds: int,
     *     chunk_bytes: int,
     *     stream_max_length: int,
     * }
     */
    private function clamavConfig(): array
    {
        $rawConfig = $this->config->get('form-builder.file_scanning.drivers.clamav', []);
        /** @var array<string, mixed> $clamav */
        $clamav = is_array($rawConfig) ? $rawConfig : [];

        return [
            'socket' => $this->nonEmptyString(
                $clamav['socket'] ?? null,
                self::DEFAULT_CLAMAV_SOCKET,
            ),
            'connect_timeout_seconds' => $this->positiveInt(
                $clamav['connect_timeout_seconds'] ?? null,
                self::DEFAULT_CONNECT_TIMEOUT_SECONDS,
            ),
            'read_timeout_seconds' => $this->positiveInt(
                $clamav['read_timeout_seconds'] ?? null,
                self::DEFAULT_READ_TIMEOUT_SECONDS,
            ),
            'chunk_bytes' => $this->positiveInt(
                $clamav['chunk_bytes'] ?? null,
                self::DEFAULT_CHUNK_BYTES,
            ),
            'stream_max_length' => $this->positiveInt(
                $clamav['stream_max_length'] ?? null,
                self::DEFAULT_STREAM_MAX_LENGTH,
            ),
        ];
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
