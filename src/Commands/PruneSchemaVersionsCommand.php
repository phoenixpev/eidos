<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Models\FormSchemaVersion;
use Eidos\Forms\Schema\History\SchemaArchive;
use Illuminate\Console\Command;

final class PruneSchemaVersionsCommand extends Command
{
    private const DEFAULT_OLDER_THAN_DAYS = 365;

    protected $signature = 'form-builder:prune-schema-versions
        {--older-than=365 : Delete unreferenced schema versions older than this many days}
        {--dry-run : Report how many unreferenced schema versions would be deleted without deleting them}';

    protected $description = 'Prune unreferenced archived Eidos form schema versions';

    public function handle(SchemaArchive $archive): int
    {
        $rawOlderThan = $this->option('older-than');
        $olderThanDays = match (true) {
            $rawOlderThan === null => self::DEFAULT_OLDER_THAN_DAYS,
            is_int($rawOlderThan) => $rawOlderThan >= 1 ? $rawOlderThan : false,
            is_string($rawOlderThan) => filter_var($rawOlderThan, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
            default => false,
        };

        if ($olderThanDays === false) {
            $this->error('The --older-than option must be a positive integer.');

            return self::FAILURE;
        }

        $model = new FormSchemaVersion;
        $table = $model->getTable();
        if (! $model->getConnection()->getSchemaBuilder()->hasTable($table)) {
            $this->warn("Table [{$table}] does not exist; skipping schema version pruning.");

            return self::SUCCESS;
        }

        if ((bool) $this->option('dry-run')) {
            $wouldDelete = $archive->countUnreferenced($olderThanDays);
            $this->info("[dry-run] Would prune {$wouldDelete} unreferenced schema version(s) older than {$olderThanDays} day(s).");

            return self::SUCCESS;
        }

        $deleted = $archive->pruneUnreferenced($olderThanDays);
        $this->info("Pruned {$deleted} unreferenced schema version(s) older than {$olderThanDays} day(s).");

        return self::SUCCESS;
    }
}
