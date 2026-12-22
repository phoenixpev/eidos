<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\ErasureOutcome;
use Eidos\Forms\Privacy\Dsr\ErasurePlanItem;
use Eidos\Forms\Privacy\Dsr\PrivacyRecordRef;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\Models\FormLegalHold;
use Eidos\Forms\Privacy\Models\FormSubjectIndex;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\LegalHoldScope;
use Eidos\Forms\Privacy\Retention\LegalHoldSubjectRef;
use Eidos\Forms\Privacy\Retention\RetentionAnchor;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Retention\StoredFileRef;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

final class TempUploadsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_temp_uploads';

    public function __construct(
        private readonly ?SubjectNormalizer $normalizer = null,
        private readonly ?PrivacyManager $privacy = null,
        ?Container $container = null,
    ) {
        // Ignore boot-time container capture so dependencies resolve against the active Octane sandbox.
        unset($container);
    }

    public function name(): string
    {
        return self::RESOURCE_NAME;
    }

    public function supportsFormScope(): bool
    {
        return true;
    }

    public function supportsTenantScope(): bool
    {
        return true;
    }

    public function defaultPolicy(): RetentionPolicy
    {
        $hours = 24;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.uploads.prune_after_hours', 24);
            if (is_int($raw) && $raw >= 0) {
                $hours = $raw;
            } elseif (is_numeric($raw) && (int) $raw >= 0) {
                $hours = (int) $raw;
            }
        }

        return RetentionPolicy::hours($hours)->from(RetentionAnchor::createdAt());
    }

    public function supportsAnonymise(): bool
    {
        return false;
    }

    /**
     * @return Builder<TempUpload>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<TempUpload> $query */
        $query = TempUpload::query();

        if ($tenantId !== null) {
            $normalized = TenantContext::normalize($tenantId);
            if ($normalized !== null) {
                $query->where('tenant_id', $normalized);
            } else {
                $query->whereNull('tenant_id');
            }
        }

        $now = CarbonImmutable::now('UTC');
        $anchor = $policy->getAnchor(RetentionAnchor::createdAt());
        $column = $anchor->column === RetentionAnchor::UPDATED_AT ? 'updated_at' : 'created_at';

        $query->where(static function (Builder $scope) use ($now, $column, $cutoff): void {
            $scope->where('expires_at', '<=', $now)
                ->orWhere($column, '<=', $cutoff);
        });

        return $query;
    }

    /**
     * Return both staged temp objects AND private quarantine objects (plus explicit metaPath if stored).
     *
     * @return iterable<StoredFileRef>
     */
    public function files(Model $record): iterable
    {
        if (! $record instanceof TempUpload) {
            return [];
        }

        $refs = [];
        $seen = [];

        if ($record->disk !== '' && $record->path !== '' && ! str_contains($record->path, "\0")) {
            $key = $record->disk."\0".$record->path;
            $seen[$key] = true;
            $refs[] = new StoredFileRef(
                disk: $record->disk,
                path: $record->path,
                fieldPath: $record->field_path,
                originalName: $record->original_name !== '' ? $record->original_name : null,
                mimeType: $record->detected_mime,
                sizeBytes: $record->size,
            );
        }

        if (
            $record->quarantine_disk !== null
            && $record->quarantine_disk !== ''
            && $record->quarantine_path !== null
            && $record->quarantine_path !== ''
            && ! str_contains($record->quarantine_path, "\0")
        ) {
            $key = $record->quarantine_disk."\0".$record->quarantine_path;
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $refs[] = new StoredFileRef(
                    disk: $record->quarantine_disk,
                    path: $record->quarantine_path,
                    fieldPath: $record->field_path,
                    originalName: $record->original_name !== '' ? $record->original_name : null,
                    mimeType: $record->detected_mime,
                    sizeBytes: $record->size,
                );
            }
        }

        $meta = $record->getAttribute('meta');
        if (is_array($meta)) {
            $metaPath = $meta['metaPath'] ?? ($meta['meta_path'] ?? null);
            if (is_string($metaPath) && trim($metaPath) !== '' && ! str_contains($metaPath, "\0") && $record->disk !== '') {
                $cleanMetaPath = trim($metaPath);
                $key = $record->disk."\0".$cleanMetaPath;
                if (! isset($seen[$key])) {
                    $refs[] = new StoredFileRef(
                        disk: $record->disk,
                        path: $cleanMetaPath,
                        fieldPath: $record->field_path,
                    );
                }
            }
        }

        return $refs;
    }

    public function delete(Model $record): void
    {
        $upload = $this->requireTempUpload($record);

        // Delete staged temp and private quarantine objects BEFORE deleting the DB row.
        $fileResult = $this->deleteFiles($this->files($upload));
        if ($fileResult['errors'] > 0) {
            $this->logFileDeleteFailure($upload->id, $fileResult['errors']);

            throw new RuntimeException("Failed to delete {$fileResult['errors']} stored file(s) for temp upload [{$upload->id}].");
        }

        DB::transaction(function () use ($upload): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $upload->id,
                $upload->tenant_id,
            );
            $upload->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        throw new LogicException('Temporary uploads do not support anonymisation; delete expired or erased uploads instead.');
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void
    {
        $this->delete($record);
    }

    public function legalHoldKey(Model $record): LegalHoldSubjectRef
    {
        $upload = $this->requireTempUpload($record);
        $normalizedTenant = TenantContext::normalize($upload->tenant_id);
        $hashes = $upload->owner_key_hash !== ''
            ? [['type' => 'owner_key_hash', 'hash' => $upload->owner_key_hash]]
            : [];
        $hashes = $this->mergeIndexHashes($hashes, $normalizedTenant, $upload->id);

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $upload->form_key,
            submissionId: null,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $upload->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        $hashes = $this->resolveNormalizer()->hashesForIdentity($subject);
        $normalizedTenant = TenantContext::normalize($subject->tenantId());
        $ownerKey = $subject->ownerKey();

        /** @var array<string, array{role: 'subject'|'mention', fieldPaths: list<string>, matchedBy: string}> $matches */
        $matches = [];

        foreach ($index->groupedByRecord(self::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            $matches[$entry['recordId']] = [
                'role' => $entry['role'],
                'fieldPaths' => $entry['fieldPaths'],
                'matchedBy' => 'index',
            ];
        }

        if ($ownerKey !== null) {
            $ownerKeyHash = hash('sha256', $ownerKey);
            $ownerQuery = TempUpload::query()->where('owner_key_hash', $ownerKeyHash);
            if ($normalizedTenant !== null) {
                $ownerQuery->where('tenant_id', $normalizedTenant);
            } else {
                $ownerQuery->whereNull('tenant_id');
            }

            foreach ($ownerQuery->get(['id']) as $row) {
                if (! isset($matches[$row->id])) {
                    $matches[$row->id] = [
                        'role' => 'subject',
                        'fieldPaths' => [],
                        'matchedBy' => 'owner_key',
                    ];
                } else {
                    $matches[$row->id]['role'] = 'subject';
                }
            }
        }

        if ($matches === []) {
            /** @var LazyCollection<int, PrivacyRecordRef> $empty */
            $empty = new LazyCollection([]);

            return $empty;
        }

        $ids = array_keys($matches);
        sort($ids);

        return LazyCollection::make(function () use ($ids, $matches, $normalizedTenant) {
            foreach (array_chunk($ids, 500) as $idChunk) {
                $query = TempUpload::query()->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $query->where('tenant_id', $normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $upload) {
                    $match = $matches[$upload->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    $fileRefs = [];
                    foreach ($this->files($upload) as $ref) {
                        $fileRefs[] = $ref;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $upload->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'] !== [] ? $match['fieldPaths'] : [$upload->field_path],
                        tenantId: $upload->tenant_id,
                        formKey: $upload->form_key,
                        fileCount: count($fileRefs),
                        fileBytes: $upload->size,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $upload = $this->findUpload($ref->recordId, $ref->tenantId);
        if ($upload === null) {
            return;
        }

        $writer->addJson("temp_uploads/{$upload->id}.json", [
            'id' => $upload->id,
            'form_key' => $upload->form_key,
            'field_path' => $upload->field_path,
            'status' => $upload->status->value,
            'original_name' => $upload->original_name,
            'detected_mime' => $upload->detected_mime,
            'size' => $upload->size,
            'checksum_sha256' => $upload->checksum_sha256,
            'scan_status' => $upload->scan_status,
            'expires_at' => $upload->expires_at->toIso8601String(),
            'created_at' => $upload->created_at?->toIso8601String(),
        ]);

        // Export only the staged original file if clean/non-quarantined; never bundle quarantined malware bytes.
        if ($upload->status->value !== 'quarantined' && $upload->disk !== '' && $upload->path !== '') {
            $filename = $this->sanitizeSegment($upload->original_name !== '' ? $upload->original_name : basename($upload->path));
            $writer->addFileFromDisk($upload->disk, $upload->path, "temp_uploads/files/{$upload->id}/{$filename}");
        }
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        $upload = $this->findUpload($ref->recordId, $ref->tenantId);
        $fileCount = 0;
        if ($upload !== null) {
            foreach ($this->files($upload) as $_) {
                $fileCount++;
            }
        }

        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'delete',
            fieldPaths: $ref->matchedFieldPaths,
            fileCount: $fileCount,
            fileBytes: $upload !== null ? $upload->size : 0,
            tenantId: $ref->tenantId,
            formKey: $ref->formKey ?? $upload?->form_key,
            matchedBy: $ref->matchedBy,
        );
    }

    public function erase(ErasurePlanItem $item): ErasureOutcome
    {
        if ($item->action === 'withheld') {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
        }

        $upload = $this->findUpload($item->recordId, $item->tenantId);
        if ($upload === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        // Delete BOTH staged temp disk objects AND private quarantine disk objects before row deletion.
        $fileResult = $this->deleteFiles($this->files($upload));
        if ($fileResult['errors'] > 0) {
            $this->logFileDeleteFailure($upload->id, $fileResult['errors']);

            return new ErasureOutcome(
                resource: self::RESOURCE_NAME,
                recordId: $upload->id,
                status: 'failed',
                filesDeleted: $fileResult['deleted'],
                fileErrors: $fileResult['errors'],
                error: 'file_delete_failed',
            );
        }

        DB::transaction(function () use ($upload): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $upload->id,
                $upload->tenant_id,
            );
            $upload->delete();
        });

        return new ErasureOutcome(
            resource: self::RESOURCE_NAME,
            recordId: $upload->id,
            status: 'deleted',
            filesDeleted: $fileResult['deleted'],
            fileErrors: 0,
        );
    }

    /**
     * @param  iterable<StoredFileRef>  $refs
     * @return array{deleted: int, errors: int}
     */
    private function deleteFiles(iterable $refs): array
    {
        $deleted = 0;
        $errors = 0;

        foreach ($refs as $ref) {
            try {
                $disk = Storage::disk($ref->disk);
                if (! $disk->exists($ref->path)) {
                    continue;
                }

                if (! $disk->delete($ref->path)) {
                    $errors++;
                } else {
                    $deleted++;
                }
            } catch (Throwable) {
                $errors++;
            }
        }

        return ['deleted' => $deleted, 'errors' => $errors];
    }

    private function findUpload(string $id, ?string $tenantId): ?TempUpload
    {
        $query = TempUpload::query()->whereKey($id);
        if ($tenantId !== null) {
            $normalized = TenantContext::normalize($tenantId);
            if ($normalized !== null) {
                $query->where('tenant_id', $normalized);
            } else {
                $query->whereNull('tenant_id');
            }
        }

        return $query->first();
    }

    private function requireTempUpload(Model $record): TempUpload
    {
        if (! $record instanceof TempUpload) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.TempUpload::class.'.');
        }

        return $record;
    }

    private function sanitizeSegment(string $value): string
    {
        $base = basename(str_replace('\\', '/', $value));
        $cleaned = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base) ?? 'file';
        $trimmed = trim($cleaned, '._-');

        return $trimmed !== '' ? $trimmed : 'file';
    }

    /**
     * @param  list<array{type: string, hash: string}>  $hashes
     * @return list<array{type: string, hash: string}>
     */
    private function mergeIndexHashes(array $hashes, ?string $normalizedTenant, ?string $recordId): array
    {
        if ($hashes === [] || $recordId === null) {
            return $hashes;
        }

        // LegalHoldService skips form_subject_index when subjectHashes is non-empty, so union index rows if a subject hold is active.
        $holdQuery = FormLegalHold::query()
            ->active()
            ->where('scope_type', LegalHoldScope::TYPE_SUBJECT);
        if ($normalizedTenant !== null) {
            $holdQuery->where('tenant_id', $normalizedTenant);
        } else {
            $holdQuery->whereNull('tenant_id');
        }

        if (! $holdQuery->exists()) {
            return $hashes;
        }

        $seen = [];
        foreach ($hashes as $entry) {
            $seen[$entry['type'].'|'.$entry['hash']] = true;
        }

        $indexRows = FormSubjectIndex::query()
            ->where('resource', self::RESOURCE_NAME)
            ->where('record_id', $recordId)
            ->when(
                $normalizedTenant !== null,
                static fn ($q) => $q->where('tenant_id', $normalizedTenant),
                static fn ($q) => $q->whereNull('tenant_id'),
            )
            ->get(['identifier_type', 'identifier_hash']);

        foreach ($indexRows as $row) {
            $key = $row->identifier_type.'|'.$row->identifier_hash;
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $hashes[] = ['type' => $row->identifier_type, 'hash' => $row->identifier_hash];
            }
        }

        return $hashes;
    }

    private function logFileDeleteFailure(string $uploadId, int $errorCount): void
    {
        try {
            if ($this->resolveContainer()->bound('log')) {
                Log::warning('Skipping temp upload privacy deletion because disk object deletion failed.', [
                    'resource' => self::RESOURCE_NAME,
                    'upload_id' => $uploadId,
                    'file_errors' => $errorCount,
                ]);
            }
        } catch (Throwable) {
            // Logging failures must not alter the skip-on-file-error safety guarantee.
        }
    }

    private function resolveNormalizer(): SubjectNormalizer
    {
        if ($this->normalizer !== null) {
            return $this->normalizer;
        }

        $container = $this->resolveContainer();
        if ($container->bound(SubjectNormalizer::class)) {
            return $container->make(SubjectNormalizer::class);
        }

        return new SubjectNormalizer($container);
    }

    private function resolvePrivacyManager(): PrivacyManager
    {
        if ($this->privacy !== null) {
            return $this->privacy;
        }

        $container = $this->resolveContainer();
        if ($container->bound(PrivacyManager::class)) {
            return $container->make(PrivacyManager::class);
        }

        return new PrivacyManager($container);
    }

    private function resolveContainer(): Container
    {
        return IlluminateContainer::getInstance();
    }
}
