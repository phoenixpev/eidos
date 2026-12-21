<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Persistence\TempUploadStore;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class PruneUploadsCommand extends Command
{
    private const int CHUNK_SIZE = 100;

    private const int DEFAULT_QUARANTINE_RETENTION_DAYS = 30;

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * @var list<string>
     */
    private const array PRUNABLE_STATUSES = [
        TempUploadStatus::Uploaded->value,
        TempUploadStatus::Clean->value,
        TempUploadStatus::ScanFailed->value,
        TempUploadStatus::Rejected->value,
        TempUploadStatus::Expired->value,
        TempUploadStatus::Deleted->value,
    ];

    protected $signature = 'form-builder:prune-uploads
        {--hours= : Delete temporary uploads older than this many hours}';

    protected $description = 'Prune expired temporary Eidos form uploads, ledger records, and expired quarantine objects';

    public function handle(TempUploadStore $uploads, ConfigRepository $config): int
    {
        $rawHours = $this->option('hours');
        $hours = null;

        if ($rawHours !== null && $rawHours !== '') {
            $validatedHours = is_int($rawHours)
                ? ($rawHours >= 1 ? $rawHours : false)
                : (is_string($rawHours) ? filter_var($rawHours, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);

            if ($validatedHours === false) {
                $this->error('The --hours option must be a positive integer.');

                return self::FAILURE;
            }

            $hours = $validatedHours;
        }

        $deleted = $uploads->pruneExpired($hours);
        $this->info("Pruned {$deleted} expired temporary upload(s).");

        $ledger = $uploads->getLedger();
        if ($ledger !== null && $ledger->isAvailable()) {
            $now = CarbonImmutable::now('UTC');
            $this->deleteExpiredLedgerObjects($ledger, $now);
            $ledgerExpired = $ledger->pruneExpired($now);

            if ($ledgerExpired > 0) {
                $this->info("Pruned {$ledgerExpired} expired upload ledger record(s).");
            }

            $retentionDays = $this->readNonNegativeInt(
                $config,
                'form-builder.file_scanning.quarantine.retention_days',
                self::DEFAULT_QUARANTINE_RETENTION_DAYS,
            );
            $quarantineCutoff = $now->subDays($retentionDays);
            $quarantinedDeleted = $this->pruneQuarantinedWithObjects($ledger, $quarantineCutoff);

            if ($quarantinedDeleted > 0) {
                $this->info("Pruned {$quarantinedDeleted} expired quarantined upload(s).");
            }
        }

        return self::SUCCESS;
    }

    private function deleteExpiredLedgerObjects(TempUploadRepositoryContract $ledger, CarbonImmutable $now): void
    {
        $cutoffString = $now->utc()->toDateTimeString();
        $lastId = '';

        while (true) {
            $query = $this->newQuery($ledger)
                ->select(['id', 'disk', 'path'])
                ->whereIn('status', self::PRUNABLE_STATUSES)
                ->where('expires_at', '<=', $cutoffString)
                ->orderBy('id')
                ->limit(self::CHUNK_SIZE);

            if ($lastId !== '') {
                $query->where('id', '>', $lastId);
            }

            $rows = $query->get();
            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $lastId = $row->id;
                $this->deleteObjectWithSidecar($row->disk, $row->path);
            }

            if ($rows->count() < self::CHUNK_SIZE) {
                break;
            }
        }
    }

    private function pruneQuarantinedWithObjects(TempUploadRepositoryContract $ledger, CarbonImmutable $cutoff): int
    {
        $cutoffString = $cutoff->utc()->toDateTimeString();
        $lastId = '';
        /** @var list<string> $removableIds */
        $removableIds = [];
        $failedDeletes = 0;

        while (true) {
            $query = $this->newQuery($ledger)
                ->select(['id', 'quarantine_disk', 'quarantine_path', 'scanned_at', 'updated_at'])
                ->where('status', TempUploadStatus::Quarantined->value)
                ->orderBy('id')
                ->limit(self::CHUNK_SIZE);

            $this->applyQuarantineCutoff($query->getQuery(), $cutoffString);

            if ($lastId !== '') {
                $query->where('id', '>', $lastId);
            }

            $rows = $query->get();
            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $lastId = $row->id;
                if ($this->deleteStorageObject($row->quarantine_disk, $row->quarantine_path)) {
                    $removableIds[] = $row->id;
                } else {
                    $failedDeletes++;
                }
            }

            if ($rows->count() < self::CHUNK_SIZE) {
                break;
            }
        }

        if ($failedDeletes === 0) {
            return $ledger->pruneQuarantined($cutoff);
        }

        $deleted = 0;
        foreach (array_chunk($removableIds, self::CHUNK_SIZE) as $idChunk) {
            $deleteQuery = $this->newQuery($ledger)
                ->whereIn('id', $idChunk)
                ->where('status', TempUploadStatus::Quarantined->value)
                ->toBase();
            $this->applyQuarantineCutoff($deleteQuery, $cutoffString);
            $deleted += $deleteQuery->delete();
        }

        $this->warn("Skipped {$failedDeletes} quarantined upload(s) whose underlying objects could not be deleted.");

        return $deleted;
    }

    private function deleteObjectWithSidecar(?string $disk, ?string $path): void
    {
        if ($disk === null || trim($disk) === '' || $path === null || trim($path) === '') {
            return;
        }

        $normalizedPath = $this->normalizePath($path);
        $this->deleteStorageObject($disk, $normalizedPath);

        $baseName = pathinfo($normalizedPath, PATHINFO_FILENAME);
        if (preg_match(self::UUID_PATTERN, $baseName) === 1) {
            $dir = dirname($normalizedPath);
            $sidecarPath = ($dir !== '' && $dir !== '.' ? $dir.'/' : '').strtolower($baseName).'.meta.json';
            $this->deleteStorageObject($disk, $sidecarPath);
        }
    }

    private function deleteStorageObject(?string $disk, ?string $path): bool
    {
        if ($disk === null || trim($disk) === '' || $path === null || trim($path) === '') {
            return true;
        }

        try {
            $storage = Storage::disk($disk);
            if (! $storage->exists($path)) {
                return true;
            }

            return $storage->delete($path) || ! $storage->exists($path);
        } catch (Throwable) {
            return false;
        }
    }

    private function applyQuarantineCutoff(QueryBuilder $query, string $cutoffString): void
    {
        $query->where(static function (QueryBuilder $nested) use ($cutoffString): void {
            $nested->where(static function (QueryBuilder $withScanned) use ($cutoffString): void {
                $withScanned->whereNotNull('scanned_at')
                    ->where('scanned_at', '<=', $cutoffString);
            })->orWhere(static function (QueryBuilder $withoutScanned) use ($cutoffString): void {
                $withoutScanned->whereNull('scanned_at')
                    ->where('updated_at', '<=', $cutoffString);
            });
        });
    }

    private function readNonNegativeInt(ConfigRepository $config, string $key, int $default): int
    {
        $raw = $config->get($key, $default);

        return is_int($raw) && $raw >= 0
            ? $raw
            : (is_numeric($raw) && (int) $raw >= 0 ? (int) $raw : $default);
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $collapsed = preg_replace('#/+#', '/', $normalized);

        return is_string($collapsed) ? $collapsed : $normalized;
    }

    /**
     * @return EloquentBuilder<TempUpload>
     */
    private function newQuery(TempUploadRepositoryContract $ledger): EloquentBuilder
    {
        $model = new TempUpload;
        if ($ledger instanceof TempUploadLedger) {
            $model->setTable($ledger->tableName());
        }

        return $model->newQuery();
    }
}
