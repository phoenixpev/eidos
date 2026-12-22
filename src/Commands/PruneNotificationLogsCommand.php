<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

final class PruneNotificationLogsCommand extends Command
{
    private const CHUNK_SIZE = 500;

    protected $signature = 'form-builder:prune-notification-logs
        {--days= : Override retention days (defaults to form-builder.notifications.log_retention_days)}
        {--dry-run : Report how many notification log rows would be pruned without deleting}';

    protected $description = 'Prune expired Eidos form notification log records';

    public function handle(ConfigRepository $config, ConnectionResolverInterface $db): int
    {
        $daysOption = $this->option('days');
        if ($daysOption !== null && $daysOption !== '') {
            if (! is_numeric($daysOption) || (int) $daysOption < 1) {
                $this->error('The --days option must be a positive integer.');

                return self::FAILURE;
            }

            $days = (int) $daysOption;
        } else {
            $configured = $config->get('form-builder.notifications.log_retention_days', 180);
            $days = is_int($configured) && $configured >= 1
                ? $configured
                : (is_numeric($configured) && (int) $configured >= 1 ? (int) $configured : 180);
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

            return self::SUCCESS;
        }

        $deleted = 0;

        while (true) {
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
        }

        $this->info("Pruned {$deleted} notification log row(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
