<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormAiRun;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Schema;

final class PruneAiRunsCommand extends Command
{
    private const int DEFAULT_BATCH_SIZE = 500;

    protected $signature = 'form-builder:prune-ai-runs
        {--days= : Delete AI run logs older than this many days}
        {--max-batches= : Maximum number of deletion batches to process}';

    protected $description = 'Prune expired Eidos form AI run audit records';

    public function handle(ConfigRepository $config): int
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
            $configured = $config->get('form-builder.ai.log.retention_days', 90);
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

        $table = FormAiRun::configuredTable();
        if (! Schema::hasTable($table)) {
            $this->info("Table [{$table}] does not exist; nothing to prune.");

            return self::SUCCESS;
        }

        $cutoff = CarbonImmutable::now('UTC')->subDays($days);
        $deleted = 0;
        $batches = 0;

        while ($maxBatches === null || $batches < $maxBatches) {
            $ids = FormAiRun::query()
                ->where('created_at', '<=', $cutoff)
                ->orderBy('id')
                ->limit(self::DEFAULT_BATCH_SIZE)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted += FormAiRun::query()->whereIn('id', $ids)->delete();
            $batches++;
        }

        $this->info("Pruned {$deleted} AI run record(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
