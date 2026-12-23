<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class QuarantineCommand extends Command
{
    private const int CHUNK_SIZE = 100;

    private const int LIST_LIMIT = 500;

    private const int DEFAULT_RETENTION_DAYS = 30;

    protected $signature = 'form-builder:quarantine
        {action=list : Action to perform (list, purge, delete)}
        {--id= : Specific quarantined upload ULID to delete}
        {--older-than= : Override retention days for purge}
        {--tenant= : Filter quarantined uploads by tenant ID}
        {--since= : Filter quarantined uploads scanned at or after this ISO date/time}
        {--reveal-names : Decrypt and display original filenames}';

    protected $description = 'Inspect, purge, or delete quarantined form uploads without exposing filenames';

    public function handle(TempUploadRepositoryContract $ledger, ConfigRepository $config): int
    {
        if (! $ledger->isAvailable()) {
            $this->error('The form_temp_uploads table is not available. Run migrations first.');

            return self::FAILURE;
        }

        $rawAction = $this->argument('action');
        $action = is_string($rawAction) ? strtolower(trim($rawAction)) : 'list';

        return match ($action) {
            'list' => $this->handleList($ledger),
            'purge' => $this->handlePurge($ledger, $config),
            'delete' => $this->handleDelete($ledger),
            default => $this->handleUnknownAction($action),
        };
    }

    private function handleList(TempUploadRepositoryContract $ledger): int
    {
        $resolvedTenant = $this->resolveTenantFilter();
        if (! $resolvedTenant['valid']) {
            return self::FAILURE;
        }
        $tenantFilter = $resolvedTenant['tenant'];

        $rawSince = $this->option('since');
        $sinceCutoff = null;
        if (is_string($rawSince) && trim($rawSince) !== '') {
            try {
                $sinceCutoff = CarbonImmutable::parse(trim($rawSince), 'UTC')->utc()->toDateTimeString();
            } catch (Throwable) {
                $this->error('The --since option must be a valid date or datetime string.');

                return self::FAILURE;
            }
        }

        $revealNames = (bool) $this->option('reveal-names');

        $columns = [
            'id',
            'tenant_id',
            'form_key',
            'field_path',
            'scan_driver',
            'scan_signatures',
            'size',
            'checksum_sha256',
            'scanned_at',
        ];
        if ($revealNames) {
            $columns[] = 'original_name';
        }

        $baseQuery = $this->newQuery($ledger)
            ->where('status', TempUploadStatus::Quarantined->value);

        if ($tenantFilter !== null) {
            $baseQuery->where('tenant_id', $tenantFilter);
        }

        if ($sinceCutoff !== null) {
            $this->applyQuarantineSince($baseQuery->getQuery(), $sinceCutoff);
        }

        $rows = (clone $baseQuery)
            ->select($columns)
            ->orderByDesc('scanned_at')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        if ($rows->isEmpty()) {
            $this->info('No quarantined uploads found.');

            return self::SUCCESS;
        }

        $headers = ['ID', 'Tenant', 'Form', 'Field', 'Driver', 'Signatures', 'Size (bytes)', 'SHA-256', 'Scanned At'];
        if ($revealNames) {
            $headers[] = 'Filename';
        }

        /** @var list<list<string>> $tableRows */
        $tableRows = [];
        foreach ($rows as $row) {
            $signatures = is_array($row->scan_signatures) && $row->scan_signatures !== []
                ? implode(', ', $row->scan_signatures)
                : '-';

            $entry = [
                $row->id,
                $row->tenant_id ?? '-',
                $row->form_key,
                $row->field_path,
                $row->scan_driver ?? '-',
                $signatures,
                (string) $row->size,
                $row->checksum_sha256 ?? '-',
                $row->scanned_at?->toIso8601String() ?? '-',
            ];

            if ($revealNames) {
                try {
                    $name = $row->getAttribute('original_name');
                    $entry[] = is_string($name) && $name !== '' ? $name : '-';
                } catch (Throwable) {
                    $entry[] = '[unreadable]';
                }
            }

            $tableRows[] = $entry;
        }

        $this->table($headers, $tableRows);

        if ($rows->count() === self::LIST_LIMIT) {
            $totalCount = (clone $baseQuery)->count();

            if ($totalCount > $rows->count()) {
                $this->warn("Output truncated: showing {$rows->count()} of {$totalCount} quarantined upload(s).");
            }
        }

        return self::SUCCESS;
    }

    private function handlePurge(TempUploadRepositoryContract $ledger, ConfigRepository $config): int
    {
        $resolvedTenant = $this->resolveTenantFilter();
        if (! $resolvedTenant['valid']) {
            return self::FAILURE;
        }
        $tenantFilter = $resolvedTenant['tenant'];

        $days = $this->resolveRetentionDays($config);
        if ($days === null) {
            $this->error('The --older-than option must be a non-negative integer.');

            return self::FAILURE;
        }

        $cutoff = CarbonImmutable::now('UTC')->subDays($days);
        $cutoffString = $cutoff->toDateTimeString();
        $lastId = '';
        $deleted = 0;
        $failedObjectDeletes = 0;

        while (true) {
            $query = $this->newQuery($ledger)
                ->select(['id', 'quarantine_disk', 'quarantine_path', 'scanned_at', 'updated_at'])
                ->where('status', TempUploadStatus::Quarantined->value)
                ->orderBy('id')
                ->limit(self::CHUNK_SIZE);

            if ($tenantFilter !== null) {
                $query->where('tenant_id', $tenantFilter);
            }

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
                if ($this->deleteQuarantineObject($row->quarantine_disk, $row->quarantine_path)) {
                    $chunkRemovableIds[] = $row->id;
                } else {
                    $failedObjectDeletes++;
                }
            }

            if ($chunkRemovableIds !== []) {
                $deleteQuery = $this->newQuery($ledger)
                    ->whereIn('id', $chunkRemovableIds)
                    ->where('status', TempUploadStatus::Quarantined->value)
                    ->toBase();

                if ($tenantFilter !== null) {
                    $deleteQuery->where('tenant_id', $tenantFilter);
                }

                $this->applyQuarantineCutoff($deleteQuery, $cutoffString);
                $deleted += $deleteQuery->delete();
            }

            if ($rows->count() < self::CHUNK_SIZE) {
                break;
            }
        }

        if ($failedObjectDeletes > 0) {
            $this->warn("Skipped {$failedObjectDeletes} quarantined upload(s) whose underlying objects could not be deleted.");
        }

        $this->info("Purged {$deleted} quarantined upload(s) older than {$days} day(s).");

        return $failedObjectDeletes === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function handleDelete(TempUploadRepositoryContract $ledger): int
    {
        $resolvedTenant = $this->resolveTenantFilter();
        if (! $resolvedTenant['valid']) {
            return self::FAILURE;
        }
        $tenantFilter = $resolvedTenant['tenant'];

        $rawId = $this->option('id');
        $id = is_string($rawId) ? trim($rawId) : '';

        if ($id === '') {
            $this->error('The --id option is required for the delete action.');

            return self::FAILURE;
        }

        $rowQuery = $this->newQuery($ledger)
            ->select([
                'id',
                'tenant_id',
                'form_key',
                'field_path',
                'status',
                'disk',
                'path',
                'quarantine_disk',
                'quarantine_path',
                'size',
                'detected_mime',
            ])
            ->where('id', $id)
            ->where('status', TempUploadStatus::Quarantined->value);

        if ($tenantFilter !== null) {
            $rowQuery->where('tenant_id', $tenantFilter);
        }

        $row = $rowQuery->first();

        if (! $row instanceof TempUpload) {
            $this->error("Quarantined upload [{$id}] not found.");

            return self::FAILURE;
        }

        if (! $this->deleteQuarantineObject($row->quarantine_disk, $row->quarantine_path)) {
            $this->error("Failed to delete underlying quarantine object for [{$id}].");

            return self::FAILURE;
        }

        if ($row->disk !== '' && $row->path !== '' && ! $this->deleteQuarantineObject($row->disk, $row->path)) {
            $this->error("Failed to delete underlying temp object for [{$id}].");

            return self::FAILURE;
        }

        $ledger->transition($row, TempUploadStatus::Deleted, [
            'quarantine_disk' => null,
            'quarantine_path' => null,
        ]);

        $this->info("Deleted quarantined upload [{$id}].");

        return self::SUCCESS;
    }

    /**
     * @return array{valid: bool, tenant: string|null}
     */
    private function resolveTenantFilter(): array
    {
        $rawTenant = $this->option('tenant');
        if ($rawTenant === null) {
            return ['valid' => true, 'tenant' => null];
        }

        if (! is_string($rawTenant)) {
            $this->error('The --tenant option contains an invalid tenant identifier.');

            return ['valid' => false, 'tenant' => null];
        }

        if (trim($rawTenant) === '') {
            return ['valid' => true, 'tenant' => null];
        }

        try {
            return ['valid' => true, 'tenant' => TenantContext::normalize($rawTenant)];
        } catch (Throwable) {
            $this->error('The --tenant option contains an invalid tenant identifier.');

            return ['valid' => false, 'tenant' => null];
        }
    }

    private function handleUnknownAction(string $action): int
    {
        $this->error("Unknown quarantine action [{$action}]. Expected 'list', 'purge', or 'delete'.");

        return self::FAILURE;
    }

    private function resolveRetentionDays(ConfigRepository $config): ?int
    {
        $rawDays = $this->option('older-than');
        if ($rawDays !== null && $rawDays !== '') {
            $validated = is_int($rawDays)
                ? ($rawDays >= 0 ? $rawDays : false)
                : (is_string($rawDays) ? filter_var($rawDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false);

            return $validated === false ? null : $validated;
        }

        $configured = $config->get('form-builder.file_scanning.quarantine.retention_days', self::DEFAULT_RETENTION_DAYS);

        return is_int($configured) && $configured >= 0
            ? $configured
            : (is_numeric($configured) && (int) $configured >= 0 ? (int) $configured : self::DEFAULT_RETENTION_DAYS);
    }

    private function deleteQuarantineObject(?string $disk, ?string $path): bool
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

    private function applyQuarantineSince(QueryBuilder $query, string $sinceString): void
    {
        $query->where(static function (QueryBuilder $nested) use ($sinceString): void {
            $nested->where(static function (QueryBuilder $withScanned) use ($sinceString): void {
                $withScanned->whereNotNull('scanned_at')
                    ->where('scanned_at', '>=', $sinceString);
            })->orWhere(static function (QueryBuilder $withoutScanned) use ($sinceString): void {
                $withoutScanned->whereNull('scanned_at')
                    ->where('updated_at', '>=', $sinceString);
            });
        });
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
