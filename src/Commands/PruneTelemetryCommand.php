<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Contracts\TelemetryDriverContract;
use Eidos\Forms\Drivers\Telemetry\DatabaseTelemetryDriver;
use Eidos\Forms\Drivers\Telemetry\TelemetryManager;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class PruneTelemetryCommand extends Command
{
    protected $signature = 'form-builder:prune-telemetry
        {--days= : Delete telemetry events older than this many days}
        {--max-batches= : Maximum number of deletion batches to process}';

    protected $description = 'Prune expired Eidos form telemetry events';

    public function handle(TelemetryManager $telemetry, ConfigRepository $config): int
    {
        $rawDays = $this->option('days');
        if ($rawDays !== null && $rawDays !== '') {
            $validatedDays = is_int($rawDays)
                ? ($rawDays >= 0 ? $rawDays : false)
                : (is_string($rawDays) ? filter_var($rawDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false);

            if ($validatedDays === false) {
                $this->error('The --days option must be a non-negative integer.');

                return self::FAILURE;
            }

            $days = $validatedDays;
        } else {
            $configured = $config->get('form-builder.telemetry.retention_days', 90);
            $days = is_int($configured) && $configured >= 0
                ? $configured
                : (is_numeric($configured) && (int) $configured >= 0 ? (int) $configured : 90);
        }

        $rawMaxBatches = $this->option('max-batches');
        $maxBatches = null;
        if ($rawMaxBatches !== null && $rawMaxBatches !== '') {
            $validatedMaxBatches = is_int($rawMaxBatches)
                ? ($rawMaxBatches >= 1 ? $rawMaxBatches : false)
                : (is_string($rawMaxBatches) ? filter_var($rawMaxBatches, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);

            if ($validatedMaxBatches === false) {
                $this->error('The --max-batches option must be a positive integer.');

                return self::FAILURE;
            }

            $maxBatches = $validatedMaxBatches;
        }

        $driverName = $telemetry->getDefaultDriver();

        /** @var TelemetryDriverContract $driver */
        $driver = $telemetry->driver($driverName);

        $deleted = $driver instanceof DatabaseTelemetryDriver
            ? $driver->pruneOlderThan($days, $maxBatches)
            : $driver->pruneOlderThan($days);

        if ($maxBatches !== null && ! $driver instanceof DatabaseTelemetryDriver) {
            $this->warn("Telemetry driver [{$driverName}] does not support --max-batches; option was ignored.");
        }

        $this->info("Pruned {$deleted} telemetry event(s) older than {$days} day(s) [driver: {$driverName}].");

        return self::SUCCESS;
    }
}
