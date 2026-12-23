<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use Eidos\Forms\Contracts\FileScannerContract;

final class NullFileScanner implements FileScannerContract
{
    public function name(): string
    {
        return 'null';
    }

    public function scan(ScanTarget $target): ScanResult
    {
        return ScanResult::skipped(engine: $this->name());
    }

    public function health(): ScannerHealth
    {
        return ScannerHealth::healthy(driver: $this->name(), engineVersion: 'null');
    }

    public function maxScanBytes(): ?int
    {
        return null;
    }
}
