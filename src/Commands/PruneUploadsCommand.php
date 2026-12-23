<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Models\FormUploadSession;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Uploads\ResumableUploadManager;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PDOException;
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

    public function handle(
        TempUploadStore $uploads,
        ConfigRepository $config,
        ?ResumableUploadManager $resumableUploads = null,
    ): int {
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

        $now = CarbonImmutable::now('UTC');
        $failedLedgerObjectDeletes = 0;
        $failedQuarantineDeletes = 0;
        $ledger = $uploads->getLedger();
        if ($ledger !== null && $ledger->isAvailable()) {
            $failedLedgerObjectDeletes = $this->deleteExpiredLedgerObjects($ledger, $now);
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
            $quarantineResult = $this->pruneQuarantinedWithObjects($ledger, $quarantineCutoff);
            $quarantinedDeleted = $quarantineResult['deleted'];
            $failedQuarantineDeletes = $quarantineResult['failed'];

            if ($quarantinedDeleted > 0) {
                $this->info("Pruned {$quarantinedDeleted} expired quarantined upload(s).");
            }
        }

        $failedSessionExpirations = 0;
        if ($this->hasUploadSessionsTable()) {
            $manager = $resumableUploads ?? $this->resolveResumableUploadManager();
            $sessionResult = $manager->expireSessions($now);
            $failedSessionExpirations = $sessionResult['failed'];

            if ($sessionResult['expired'] > 0) {
                $this->info("Expired {$sessionResult['expired']} resumable upload session(s).");
            }

            if ($failedSessionExpirations > 0) {
                $this->warn("Failed to expire {$failedSessionExpirations} resumable upload session(s).");
            }
        }

        return ($failedLedgerObjectDeletes === 0 && $failedQuarantineDeletes === 0 && $failedSessionExpirations === 0)
            ? self::SUCCESS
            : self::FAILURE;
    }

    private function deleteExpiredLedgerObjects(TempUploadRepositoryContract $ledger, CarbonImmutable $now): int
    {
        $cutoffString = $now->utc()->toDateTimeString();
        $lastId = '';
        $failedDeletes = 0;

        while (true) {
            $query = $this->newQuery($ledger)
                ->select(['id', 'tenant_id', 'disk', 'path'])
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
                if (! $this->deleteObjectWithSidecar($row->disk, $row->path)) {
                    $failedDeletes++;
                    Log::warning('Failed to delete expired temporary upload artifact during prune.', [
                        'upload_id' => $row->id,
                        'tenant_id' => $row->tenant_id,
                        'disk' => $row->disk,
                    ]);
                }
            }

            if ($rows->count() < self::CHUNK_SIZE) {
                break;
            }
        }

        if ($failedDeletes > 0) {
            $this->warn("Failed to delete {$failedDeletes} expired temporary upload artifact(s).");
        }

        return $failedDeletes;
    }

    /**
     * @return array{deleted: int, failed: int}
     */
    private function pruneQuarantinedWithObjects(TempUploadRepositoryContract $ledger, CarbonImmutable $cutoff): array
    {
        $cutoffString = $cutoff->utc()->toDateTimeString();
        $lastId = '';
        $deleted = 0;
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

            /** @var list<string> $chunkRemovableIds */
            $chunkRemovableIds = [];
            foreach ($rows as $row) {
                $lastId = $row->id;
                if ($this->deleteStorageObject($row->quarantine_disk, $row->quarantine_path)) {
                    $chunkRemovableIds[] = $row->id;
                } else {
                    $failedDeletes++;
                }
            }

            if ($chunkRemovableIds !== []) {
                $deleteQuery = $this->newQuery($ledger)
                    ->whereIn('id', $chunkRemovableIds)
                    ->where('status', TempUploadStatus::Quarantined->value)
                    ->toBase();
                $this->applyQuarantineCutoff($deleteQuery, $cutoffString);
                $deleted += $deleteQuery->delete();
            }

            if ($rows->count() < self::CHUNK_SIZE) {
                break;
            }
        }

        if ($failedDeletes > 0) {
            $this->warn("Skipped {$failedDeletes} quarantined upload(s) whose underlying objects could not be deleted.");
        }

        return ['deleted' => $deleted, 'failed' => $failedDeletes];
    }

    private function deleteObjectWithSidecar(?string $disk, ?string $path): bool
    {
        if ($disk === null || trim($disk) === '' || $path === null || trim($path) === '') {
            return true;
        }

        $normalizedPath = $this->normalizePath($path);
        $objectDeleted = $this->deleteStorageObject($disk, $normalizedPath);

        $baseName = pathinfo($normalizedPath, PATHINFO_FILENAME);
        if (preg_match(self::UUID_PATTERN, $baseName) === 1) {
            $dir = dirname($normalizedPath);
            $sidecarPath = ($dir !== '' && $dir !== '.' ? $dir.'/' : '').strtolower($baseName).'.meta.json';
            $sidecarDeleted = $this->deleteStorageObject($disk, $sidecarPath);

            return $objectDeleted && $sidecarDeleted;
        }

        return $objectDeleted;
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

            return $storage->delete($path);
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

    private function hasUploadSessionsTable(): bool
    {
        try {
            return Schema::hasTable(FormUploadSession::configuredTable());
        } catch (QueryException|PDOException) {
            return false;
        }
    }

    private function resolveResumableUploadManager(): ResumableUploadManager
    {
        if ($this->laravel->bound(ResumableUploadManager::class)) {
            return $this->laravel->make(ResumableUploadManager::class);
        }

        return new ResumableUploadManager($this->laravel);
    }
}
