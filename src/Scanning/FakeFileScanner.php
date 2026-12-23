<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use Eidos\Forms\Contracts\FileScannerContract;
use RuntimeException;

final class FakeFileScanner implements FileScannerContract
{
    public const EICAR_SIGNATURE = 'Eicar-Test-Signature';

    /**
     * SHA-256 of the canonical 68-byte EICAR standard test file (stored as a hash so host AV never quarantines source).
     */
    private const EICAR_SHA256 = '275a021bbfb6489e54d471899f7db9d1663fc695ec2fe2a2c4538aabf651fd0f';

    private const EICAR_MARKER_PREFIX = 'EICAR-STANDARD-';

    private const EICAR_MARKER_SUFFIX = 'ANTIVIRUS-TEST-FILE';

    private const STREAM_CHUNK_BYTES = 65_536;

    /** @var array<string, string> */
    private array $infectedHashes = [];

    /** @var list<string> */
    private array $queuedFailures = [];

    /** @var list<ScanTarget> */
    private array $scannedTargets = [];

    public function __construct(
        private readonly ?int $maxScanBytes = null,
    ) {}

    public function name(): string
    {
        return 'fake';
    }

    public function scan(ScanTarget $target): ScanResult
    {
        $this->scannedTargets[] = $target;

        if ($this->queuedFailures !== []) {
            $reason = array_shift($this->queuedFailures);

            return ScanResult::error($reason, engine: $this->name(), engineVersion: 'fake-1.0');
        }

        if ($this->maxScanBytes !== null && $target->size > $this->maxScanBytes) {
            return ScanResult::unscannable('size_limit', engine: $this->name(), engineVersion: 'fake-1.0');
        }

        $declaredHash = $target->sha256 !== null ? strtolower(trim($target->sha256)) : null;
        if ($declaredHash !== null && $declaredHash !== '') {
            $signature = $this->matchHash($declaredHash);
            if ($signature !== null) {
                return ScanResult::infected([$signature], engine: $this->name(), engineVersion: 'fake-1.0');
            }
        }

        $streamResult = $this->scanTargetStream($target, $declaredHash);
        if ($streamResult !== null) {
            return $streamResult;
        }

        return ScanResult::clean(engine: $this->name(), engineVersion: 'fake-1.0');
    }

    public function health(): ScannerHealth
    {
        return ScannerHealth::healthy(driver: $this->name(), engineVersion: 'fake-1.0');
    }

    public function maxScanBytes(): ?int
    {
        return $this->maxScanBytes;
    }

    public function infect(string $sha256, string $signature = self::EICAR_SIGNATURE): self
    {
        $normalized = strtolower(trim($sha256));
        if ($normalized !== '') {
            $this->infectedHashes[$normalized] = $signature;
        }

        return $this;
    }

    public function failNext(string $reason = 'scanner_error', bool $connectionRefused = false): self
    {
        $this->queuedFailures[] = $connectionRefused ? 'connection_refused' : $reason;

        return $this;
    }

    public function reset(): self
    {
        $this->infectedHashes = [];
        $this->queuedFailures = [];
        $this->scannedTargets = [];

        return $this;
    }

    /**
     * @return list<ScanTarget>
     */
    public function scanned(): array
    {
        return $this->scannedTargets;
    }

    public function scannedCount(): int
    {
        return count($this->scannedTargets);
    }

    public function wasScanned(string $uploadId): bool
    {
        foreach ($this->scannedTargets as $target) {
            if ($target->uploadId === $uploadId) {
                return true;
            }
        }

        return false;
    }

    private function matchHash(string $sha256): ?string
    {
        if (isset($this->infectedHashes[$sha256])) {
            return $this->infectedHashes[$sha256];
        }

        if ($sha256 === self::EICAR_SHA256) {
            return self::EICAR_SIGNATURE;
        }

        return null;
    }

    private function scanTargetStream(ScanTarget $target, ?string $declaredHash): ?ScanResult
    {
        try {
            $stream = $target->stream();
        } catch (RuntimeException) {
            return ScanResult::error('read_failed', engine: $this->name(), engineVersion: 'fake-1.0');
        }

        $marker = self::EICAR_MARKER_PREFIX.self::EICAR_MARKER_SUFFIX;
        $tailLength = strlen($marker) - 1;
        $tail = '';
        $hashContext = ($declaredHash === null || $declaredHash === '') ? hash_init('sha256') : null;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, self::STREAM_CHUNK_BYTES);
                if ($chunk === false) {
                    return ScanResult::error('read_failed', engine: $this->name(), engineVersion: 'fake-1.0');
                }

                if ($chunk === '') {
                    if (feof($stream)) {
                        break;
                    }

                    return ScanResult::error('read_failed', engine: $this->name(), engineVersion: 'fake-1.0');
                }

                if ($hashContext !== null) {
                    hash_update($hashContext, $chunk);
                }

                $window = $tail.$chunk;
                if (str_contains($window, $marker)) {
                    return ScanResult::infected([self::EICAR_SIGNATURE], engine: $this->name(), engineVersion: 'fake-1.0');
                }

                $tail = strlen($window) >= $tailLength ? substr($window, -$tailLength) : $window;
            }
        } finally {
            fclose($stream);
        }

        if ($hashContext !== null) {
            $computedHash = hash_final($hashContext);
            $signature = $this->matchHash($computedHash);
            if ($signature !== null) {
                return ScanResult::infected([$signature], engine: $this->name(), engineVersion: 'fake-1.0');
            }
        }

        return null;
    }
}
