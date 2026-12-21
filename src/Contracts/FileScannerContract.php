<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Scanning\ScannerHealth;
use Eidos\Forms\Scanning\ScanResult;
use Eidos\Forms\Scanning\ScanTarget;

interface FileScannerContract
{
    public function name(): string;

    public function scan(ScanTarget $target): ScanResult;

    public function health(): ScannerHealth;

    /**
     * Maximum scannable payload size in bytes, or null when unlimited.
     */
    public function maxScanBytes(): ?int;
}
