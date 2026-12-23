<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use Eidos\Forms\Contracts\FileScannerContract;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

final class StackFileScanner implements FileScannerContract
{
    private const string ENGINE = 'stack';

    /** @var list<FileScannerContract> */
    private readonly array $scanners;

    /**
     * @param  list<FileScannerContract>  $scanners
     */
    public function __construct(
        array $scanners,
        private readonly string $strategy = 'any_infected',
    ) {
        if ($scanners === []) {
            throw new InvalidArgumentException('StackFileScanner requires at least one scanner.');
        }

        if ($this->strategy !== 'any_infected') {
            throw new InvalidArgumentException("Unsupported StackFileScanner strategy [{$this->strategy}]. Expected 'any_infected'.");
        }

        $this->scanners = $scanners;
    }

    public function name(): string
    {
        return self::ENGINE;
    }

    public function scan(ScanTarget $target): ScanResult
    {
        /** @var list<string> $infectedSignatures */
        $infectedSignatures = [];
        /** @var list<ScanResult> $errors */
        $errors = [];
        /** @var list<ScanResult> $unscannables */
        $unscannables = [];
        /** @var list<ScanResult> $skipped */
        $skipped = [];
        /** @var list<string> $versions */
        $versions = [];

        foreach ($this->scanners as $scanner) {
            try {
                $result = $scanner->scan($target);
            } catch (Throwable $exception) {
                $this->logWarning('Stacked file scanner threw an exception.', [
                    'scanner' => $scanner->name(),
                    'operation' => 'scan',
                    'exception_class' => $exception::class,
                ]);
                $result = ScanResult::error('scanner_exception', engine: $scanner->name());
            }

            if ($result->engineVersion !== null && $result->engineVersion !== '') {
                $versions[] = $scanner->name().':'.$result->engineVersion;
            }

            if ($result->isInfected()) {
                foreach ($result->signatures as $signature) {
                    if (! in_array($signature, $infectedSignatures, true)) {
                        $infectedSignatures[] = $signature;
                    }
                }
            } elseif ($result->isError()) {
                $errors[] = $result;
            } elseif ($result->isUnscannable()) {
                $unscannables[] = $result;
            } elseif ($result->isSkipped()) {
                $skipped[] = $result;
            }
        }

        $engineVersion = $versions !== [] ? implode(',', $versions) : null;

        // Precedence under any_infected: Infected > Error > Unscannable > Skipped > Clean.
        if ($infectedSignatures !== []) {
            return ScanResult::infected(
                signatures: $infectedSignatures,
                engine: self::ENGINE,
                engineVersion: $engineVersion,
            );
        }

        if ($errors !== []) {
            $firstError = $errors[0];

            return ScanResult::error(
                reason: $firstError->reason ?? 'scanner_error',
                engine: self::ENGINE,
                engineVersion: $engineVersion,
            );
        }

        if ($unscannables !== []) {
            $firstUnscannable = $unscannables[0];

            return ScanResult::unscannable(
                reason: $firstUnscannable->reason ?? 'unscannable',
                engine: self::ENGINE,
                engineVersion: $engineVersion,
            );
        }

        if ($skipped !== []) {
            return ScanResult::skipped(
                engine: self::ENGINE,
                reason: $skipped[0]->reason ?? 'scan_skipped',
            );
        }

        return ScanResult::clean(
            engine: self::ENGINE,
            engineVersion: $engineVersion,
        );
    }

    public function health(): ScannerHealth
    {
        $startedAt = hrtime(true);
        /** @var list<string> $versions */
        $versions = [];
        $firstUnhealthy = null;

        foreach ($this->scanners as $scanner) {
            try {
                $health = $scanner->health();
            } catch (Throwable $exception) {
                $this->logWarning('Stacked file scanner health check threw an exception.', [
                    'scanner' => $scanner->name(),
                    'operation' => 'health',
                    'exception_class' => $exception::class,
                ]);
                $health = ScannerHealth::unhealthy($scanner->name(), 'scanner_exception');
            }

            if ($health->engineVersion !== null && $health->engineVersion !== '') {
                $versions[] = $scanner->name().':'.$health->engineVersion;
            }

            if (! $health->healthy && $firstUnhealthy === null) {
                $firstUnhealthy = $health;
            }
        }

        $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $engineVersion = $versions !== [] ? implode(',', $versions) : null;

        if ($firstUnhealthy !== null) {
            return ScannerHealth::unhealthy(
                driver: self::ENGINE,
                reason: $firstUnhealthy->reason ?? 'scanner_unhealthy',
                engineVersion: $engineVersion,
                latencyMs: $latencyMs,
            );
        }

        return ScannerHealth::healthy(
            driver: self::ENGINE,
            engineVersion: $engineVersion,
            latencyMs: $latencyMs,
        );
    }

    public function maxScanBytes(): ?int
    {
        $min = null;

        foreach ($this->scanners as $scanner) {
            $limit = $scanner->maxScanBytes();
            if ($limit === null) {
                continue;
            }

            $min = $min === null ? $limit : min($min, $limit);
        }

        return $min;
    }

    /**
     * @param  array<string, string>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        try {
            if (IlluminateContainer::getInstance()->bound('log')) {
                Log::warning($message, $context);
            }
        } catch (Throwable) {
            // Logging failure must never disrupt scanning.
        }
    }
}
