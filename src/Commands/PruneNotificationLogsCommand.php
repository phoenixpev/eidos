<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\Log;

final class PruneNotificationLogsCommand extends Command
{
    private const CHUNK_SIZE = 500;

    private const DEFAULT_MAX_BATCHES = 100;

    protected $signature = 'form-builder:prune-notification-logs
        {--days= : Override retention days (defaults to form-builder.notifications.log_retention_days)}
        {--max-batches=100 : Maximum number of delete batches to process per run}
        {--dry-run : Report how many notification log rows would be pruned without deleting}';

    protected $description = 'Prune expired Eidos form notification log records';

    public function handle(ConfigRepository $config, ConnectionResolverInterface $db): int
    {
        $daysOption = $this->option('days');
        if ($daysOption !== null && $daysOption !== '') {
            $daysString = is_int($daysOption)
                ? (string) $daysOption
                : (is_string($daysOption) ? trim($daysOption) : '');
            if ($daysString === '' || ! ctype_digit($daysString) || (int) $daysString < 1) {
                $this->error('The --days option must be a positive integer.');

                return self::FAILURE;
            }

            $days = (int) $daysString;
        } else {
            $configured = $config->get('form-builder.notifications.log_retention_days', 180);
            $days = is_int($configured) && $configured >= 1
                ? $configured
                : (is_numeric($configured) && (int) $configured >= 1 ? (int) $configured : 180);
        }

        $maxBatchesOption = $this->option('max-batches');
        $maxBatches = self::DEFAULT_MAX_BATCHES;
        if ($maxBatchesOption !== null && $maxBatchesOption !== '') {
            $maxBatchesString = is_int($maxBatchesOption)
                ? (string) $maxBatchesOption
                : (is_string($maxBatchesOption) ? trim($maxBatchesOption) : '');
            if ($maxBatchesString === '' || ! ctype_digit($maxBatchesString) || (int) $maxBatchesString < 1) {
                $this->error('The --max-batches option must be a positive integer.');

                return self::FAILURE;
            }

            $maxBatches = (int) $maxBatchesString;
        }

        $table = FormNotificationLog::configuredTable();
        $connection = $db->connection();
        if (! $connection instanceof Connection || ! $connection->getSchemaBuilder()->hasTable($table)) {
            $this->warn("Notification log table [{$table}] does not exist; nothing was pruned.");

            return self::SUCCESS;
        }

        $cutoff = CarbonImmutable::now('UTC')->subDays($days)->toDateTimeString();
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $count = $connection->table($table)
                ->where('created_at', '<', $cutoff)
                ->count();

            $this->info("Would prune {$count} notification log row(s) older than {$days} day(s).");

            Log::info('form_builder.notification_logs.pruned', [
                'table' => $table,
                'retention_days' => $days,
                'cutoff' => $cutoff,
                'dry_run' => true,
                'would_prune' => $count,
                'max_batches' => $maxBatches,
            ]);

            return self::SUCCESS;
        }

        $deleted = 0;
        $batches = 0;
        $maxBatchesReached = false;

        while ($batches < $maxBatches) {
            $ids = $connection->table($table)
                ->where('created_at', '<', $cutoff)
                ->orderBy('created_at')
                ->limit(self::CHUNK_SIZE)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $batch = $connection->table($table)
                ->whereIn('id', $ids)
                ->delete();

            if ($batch === 0) {
                break;
            }

            $deleted += $batch;
            $batches++;

            if (count($ids) === self::CHUNK_SIZE && $batches >= $maxBatches) {
                $maxBatchesReached = true;
            }
        }

        $this->info("Pruned {$deleted} notification log row(s) older than {$days} day(s).");

        Log::info('form_builder.notification_logs.pruned', [
            'table' => $table,
            'retention_days' => $days,
            'cutoff' => $cutoff,
            'dry_run' => false,
            'deleted' => $deleted,
            'batches' => $batches,
            'max_batches' => $maxBatches,
            'max_batches_reached' => $maxBatchesReached,
        ]);

        return self::SUCCESS;
    }
}
