<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Analytics\AnalyticsAggregator;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;

final class AggregateAnalyticsCommand extends Command
{
    protected $signature = 'form-builder:aggregate-analytics
        {--date= : UTC calendar date (Y-m-d) to aggregate; defaults to yesterday}
        {--skip-purge : Skip purging raw telemetry events older than raw_retention_days}';

    protected $description = 'Aggregate raw form telemetry into daily field and funnel analytics tables';

    public function handle(AnalyticsAggregator $aggregator, ConfigRepository $config): int
    {
        if ($config->get('form-builder.analytics.enabled', false) !== true) {
            $this->warn('Form builder analytics is disabled (form-builder.analytics.enabled is false).');

            return self::SUCCESS;
        }

        $rawDate = $this->option('date');
        $dateString = is_string($rawDate) && trim($rawDate) !== ''
            ? trim($rawDate)
            : CarbonImmutable::now('UTC')->subDay()->format('Y-m-d');

        try {
            $result = $aggregator->aggregateDate($dateString);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Aggregated [%s]: %d field row(s), %d funnel row(s).',
            $result['date'],
            $result['fieldRows'],
            $result['funnelRows'],
        ));

        if ($this->option('skip-purge') !== true) {
            $purged = $aggregator->purgeRawEvents();
            $this->info("Purged {$purged} expired raw telemetry event(s).");
        }

        return self::SUCCESS;
    }
}
