<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Scanning\ScanCoordinator;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Throwable;

final class ScannerHealthCommand extends Command
{
    protected $signature = 'form-builder:scanner-health
        {--driver= : Override the configured scanner driver to check}';

    protected $description = 'Check health, version, and latency of the configured file scanner';

    public function handle(ScanCoordinator $coordinator, ConfigRepository $config): int
    {
        $rawDriver = $this->option('driver');
        $driver = is_string($rawDriver) && trim($rawDriver) !== '' ? trim($rawDriver) : null;
        $enabled = (bool) $config->get('form-builder.file_scanning.enabled', false);

        if (! $enabled && $driver === null) {
            $configuredDriver = $config->get('form-builder.file_scanning.driver', 'clamav');
            $driverLabel = is_string($configuredDriver) && trim($configuredDriver) !== ''
                ? trim($configuredDriver)
                : 'clamav';

            $this->line("Driver: {$driverLabel}");
            $this->line('Version: n/a');
            $this->line('Latency: n/a');
            $this->info('Status: disabled');

            return self::SUCCESS;
        }

        try {
            $health = $coordinator->health($driver);
        } catch (Throwable $exception) {
            $driverLabel = $driver;
            if ($driverLabel === null) {
                $configuredDriver = $config->get('form-builder.file_scanning.driver', 'clamav');
                $driverLabel = is_string($configuredDriver) && trim($configuredDriver) !== ''
                    ? trim($configuredDriver)
                    : 'clamav';
            }

            $this->line("Driver: {$driverLabel}");
            $this->line('Version: unknown');
            $this->line('Latency: n/a');
            $this->error('Status: unhealthy');
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line("Driver: {$health->driver}");
        $this->line('Version: '.($health->engineVersion ?? 'unknown'));
        $this->line('Latency: '.($health->latencyMs !== null ? "{$health->latencyMs} ms" : 'n/a'));

        $explicitNullOverride = $driver !== null && strtolower($driver) === 'null';
        if ($enabled && ! $explicitNullOverride && strtolower($health->driver) === 'null') {
            $this->warn('File scanning is enabled but resolved to the null driver; uploads are not being scanned.');
            $this->error('Status: unhealthy');
            $this->line('Reason: null_driver_enabled');

            return self::FAILURE;
        }

        if ($health->healthy) {
            $this->info('Status: healthy');

            return self::SUCCESS;
        }

        $this->error('Status: unhealthy');
        if ($health->reason !== null && $health->reason !== '') {
            $this->line("Reason: {$health->reason}");
        }

        return self::FAILURE;
    }
}
