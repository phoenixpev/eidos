<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormSchemaVersion;
use Eidos\Forms\Schema\History\SchemaArchive;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder as QueryBuilder;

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

        if ((bool) $this->option('dry-run')) {
            $wouldDelete = $this->countUnreferenced($archive, $olderThanDays);
            $this->info("[dry-run] Would prune {$wouldDelete} unreferenced schema version(s) older than {$olderThanDays} day(s).");

            return self::SUCCESS;
        }

        $deleted = $archive->pruneUnreferenced($olderThanDays);
        $this->info("Pruned {$deleted} unreferenced schema version(s) older than {$olderThanDays} day(s).");

        return self::SUCCESS;
    }

    private function countUnreferenced(SchemaArchive $archive, int $olderThanDays): int
    {
        $model = new FormSchemaVersion;
        $connection = $model->getConnection();
        $schemaTable = $model->getTable();
        $schemaBuilder = $connection->getSchemaBuilder();
        $cutoff = CarbonImmutable::now('UTC')->subDays($olderThanDays)->toDateTimeString();

        $query = $connection->table($schemaTable)
            ->where('first_seen_at', '<', $cutoff);

        foreach ($archive->getReferenceTables() as $refTable => $refColumn) {
            if (! $schemaBuilder->hasTable($refTable) || ! $schemaBuilder->hasColumn($refTable, $refColumn)) {
                continue;
            }

            $query->whereNotExists(static function (QueryBuilder $sub) use ($schemaTable, $refTable, $refColumn): void {
                $sub->selectRaw('1')
                    ->from($refTable)
                    ->whereColumn("{$refTable}.{$refColumn}", "{$schemaTable}.schema_hash");
            });
        }

        return $query->count();
    }
}
