<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use Eidos\Forms\Contracts\FileScannerContract;
use RuntimeException;

final class ClamAvFileScanner implements FileScannerContract
{
    public function __construct(
        private readonly ClamdClient $client,
    ) {}

    public function name(): string
    {
        return 'clamav';
    }

    public function scan(ScanTarget $target): ScanResult
    {
        if ($target->size > $this->client->streamMaxLength()) {
            return ScanResult::unscannable('size_limit', engine: $this->name());
        }

        try {
            $stream = $target->stream();
        } catch (RuntimeException) {
            return ScanResult::error('read_failed', engine: $this->name());
        }

        try {
            return $this->client->scanStream($stream, $target->size);
        } finally {
            fclose($stream);
        }
    }

    public function health(): ScannerHealth
    {
        return $this->client->health();
    }

    public function maxScanBytes(): ?int
    {
        return $this->client->streamMaxLength();
    }
}
