<?php

declare(strict_types=1);

namespace Eidos\Forms\Facades;

use Closure;
use Eidos\Forms\Contracts\FileScannerContract;
use Eidos\Forms\Scanning\FakeFileScanner;
use Eidos\Forms\Scanning\FileScannerManager;
use Eidos\Forms\Scanning\ScannerHealth;
use Eidos\Forms\Scanning\ScanResult;
use Eidos\Forms\Scanning\ScanTarget;
use Illuminate\Support\Facades\Facade;

/**
 * @method static FileScannerContract driver(string|null $driver = null)
 * @method static string getDefaultDriver()
 * @method static FileScannerManager extend(string $driver, Closure $callback)
 * @method static FakeFileScanner fake(FakeFileScanner|null $scanner = null)
 * @method static void clearFake()
 * @method static bool isFaking()
 * @method static FileScannerManager forgetDrivers()
 * @method static ScanResult scan(ScanTarget $target)
 * @method static ScannerHealth health()
 * @method static int|null maxScanBytes()
 * @method static string name()
 *
 * @see FileScannerManager
 */
final class FileScanner extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return FileScannerManager::class;
    }
}
