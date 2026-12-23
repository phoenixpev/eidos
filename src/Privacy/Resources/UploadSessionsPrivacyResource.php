<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormUploadSession;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\ErasureOutcome;
use Eidos\Forms\Privacy\Dsr\ErasurePlanItem;
use Eidos\Forms\Privacy\Dsr\PrivacyRecordRef;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\LegalHoldSubjectRef;
use Eidos\Forms\Privacy\Retention\RetentionAnchor;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Retention\StoredFileRef;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Uploads\ResumableUploadManager;
use Eidos\Forms\Uploads\S3MultipartUploadDriver;
use Eidos\Forms\Uploads\TusUploadDriver;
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

final class UploadSessionsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const string RESOURCE_NAME = 'form_upload_sessions';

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
            $raw = $container->make('config')->get('form-builder.resumable_uploads.session_ttl_hours', 24);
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
     * @return Builder<FormUploadSession>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormUploadSession> $query */
        $query = FormUploadSession::query();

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
     * Return tus staging files only; S3 multipart uploads are aborted via S3 API and completed uploads live in form_temp_uploads.
     *
     * @return iterable<StoredFileRef>
     */
    public function files(Model $record): iterable
    {
        if (! $record instanceof FormUploadSession) {
            return [];
        }

        if ($record->protocol !== TusUploadDriver::PROTOCOL) {
            return [];
        }

        if ($record->disk === '' || $record->path === '' || str_contains($record->path, "\0")) {
            return [];
        }

        $metadata = is_array($record->metadata) ? $record->metadata : [];
        $filename = isset($metadata['filename']) && is_string($metadata['filename']) && $metadata['filename'] !== ''
            ? $metadata['filename']
            : null;
        $mime = isset($metadata['mime']) && is_string($metadata['mime']) && $metadata['mime'] !== ''
            ? $metadata['mime']
            : null;

        return [
            new StoredFileRef(
                disk: $record->disk,
                path: $record->path,
                fieldPath: $record->field_path,
                originalName: $filename,
                mimeType: $mime,
                sizeBytes: $record->upload_offset,
            ),
        ];
    }

    public function delete(Model $record): void
    {
        $session = $this->requireSession($record);

        // Remove tus staging files or abort active S3 multipart uploads BEFORE deleting the DB row.
        $cleanup = $this->cleanupArtifacts($session);
        if ($cleanup['errors'] > 0) {
            $this->logCleanupFailure($session->id, $cleanup['errors'], $cleanup['error']);

            throw new RuntimeException("Failed to clean up {$cleanup['errors']} artifact(s) for upload session [{$session->id}].");
        }

        $this->deleteWithoutFiles($session);
    }

    public function deleteWithoutFiles(Model $record): void
    {
        $session = $this->requireSession($record);

        // `metadata` is non-nullable text; delete the row rather than attempting to write NULL.
        DB::transaction(function () use ($session): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $session->id,
                $session->tenant_id,
            );
            $session->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        throw new LogicException('Upload sessions do not support anonymisation; delete expired or erased sessions instead.');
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
        $session = $this->requireSession($record);
        $normalizedTenant = TenantContext::normalize($session->tenant_id);
        $hashes = $session->owner_key_hash !== ''
            ? [['type' => 'owner_key_hash', 'hash' => $session->owner_key_hash]]
            : [];

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $session->form_key,
            submissionId: null,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $session->id,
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
            $ownerQuery = FormUploadSession::query()->where('owner_key_hash', $ownerKeyHash);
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
                $query = FormUploadSession::query()->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $query->where('tenant_id', $normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $session) {
                    $match = $matches[$session->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    $fileCount = 0;
                    foreach ($this->files($session) as $_) {
                        $fileCount++;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $session->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'] !== [] ? $match['fieldPaths'] : [$session->field_path],
                        tenantId: $session->tenant_id,
                        formKey: $session->form_key,
                        fileCount: $fileCount,
                        fileBytes: $session->protocol === TusUploadDriver::PROTOCOL ? $session->upload_offset : 0,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $session = $this->findSession($ref->recordId, $ref->tenantId);
        if ($session === null) {
            return;
        }

        $metadata = is_array($session->metadata) ? $session->metadata : [];
        $exportedMetadata = array_intersect_key($metadata, array_flip(['filename', 'mime', 'lastModified']));

        // Exclude server-internal keys, owner_key_hash, context_idempotency_hash, s3_upload_id, and internal storage path.
        $writer->addJson("upload_sessions/{$session->id}.json", [
            'id' => $session->id,
            'protocol' => $session->protocol,
            'form_key' => $session->form_key,
            'field_path' => $session->field_path,
            'status' => $session->status->value,
            'upload_length' => $session->upload_length,
            'upload_offset' => $session->upload_offset,
            'metadata' => $exportedMetadata,
            'temp_upload_id' => $session->temp_upload_id,
            'error' => $session->error,
            'expires_at' => $session->expires_at->toIso8601String(),
            'created_at' => $session->created_at?->toIso8601String(),
            'updated_at' => $session->updated_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        unset($strategy);

        $session = $this->findSession($ref->recordId, $ref->tenantId);
        $fileCount = 0;
        if ($session !== null) {
            foreach ($this->files($session) as $_) {
                $fileCount++;
            }
        }

        $fileBytes = $session !== null && $session->protocol === TusUploadDriver::PROTOCOL
            ? $session->upload_offset
            : 0;

        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'delete',
            fieldPaths: $ref->matchedFieldPaths,
            fileCount: $fileCount,
            fileBytes: $fileBytes,
            tenantId: $ref->tenantId,
            formKey: $ref->formKey ?? $session?->form_key,
            matchedBy: $ref->matchedBy,
        );
    }

    public function erase(ErasurePlanItem $item): ErasureOutcome
    {
        if ($item->action === 'withheld') {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
        }

        $session = $this->findSession($item->recordId, $item->tenantId);
        if ($session === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        $cleanup = $this->cleanupArtifacts($session);
        if ($cleanup['errors'] > 0) {
            $this->logCleanupFailure($session->id, $cleanup['errors'], $cleanup['error']);

            return new ErasureOutcome(
                resource: self::RESOURCE_NAME,
                recordId: $session->id,
                status: 'failed',
                filesDeleted: $cleanup['deleted'],
                fileErrors: $cleanup['errors'],
                error: $cleanup['error'],
            );
        }

        // `metadata` is non-nullable text; delete the row rather than setting metadata to NULL.
        DB::transaction(function () use ($session): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $session->id,
                $session->tenant_id,
            );
            $session->delete();
        });

        return new ErasureOutcome(
            resource: self::RESOURCE_NAME,
            recordId: $session->id,
            status: 'deleted',
            filesDeleted: $cleanup['deleted'],
            fileErrors: 0,
        );
    }

    /**
     * Remove tus staging files or abort active S3 multipart uploads prior to row deletion.
     *
     * @return array{deleted: int, errors: int, error: string|null}
     */
    private function cleanupArtifacts(FormUploadSession $session): array
    {
        if ($session->protocol === TusUploadDriver::PROTOCOL) {
            $deleted = 0;
            $errors = 0;

            foreach ($this->files($session) as $ref) {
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

            return [
                'deleted' => $deleted,
                'errors' => $errors,
                'error' => $errors > 0 ? 'file_delete_failed' : null,
            ];
        }

        if (
            $session->protocol === S3MultipartUploadDriver::PROTOCOL
            && ! $session->status->isTerminal()
            && $session->s3_upload_id !== null
            && $session->s3_upload_id !== ''
        ) {
            try {
                $container = $this->resolveContainer();
                $manager = $container->bound(ResumableUploadManager::class)
                    ? $container->make(ResumableUploadManager::class)
                    : new ResumableUploadManager($container);
                $driver = $manager->driver(S3MultipartUploadDriver::PROTOCOL);
                if ($driver instanceof S3MultipartUploadDriver) {
                    $bucket = $driver->resolveSessionBucket($session);
                    $driver->resolveClient($session->disk)
                        ->abortMultipartUpload($bucket, $session->path, $session->s3_upload_id);
                }

                return ['deleted' => 0, 'errors' => 0, 'error' => null];
            } catch (Throwable) {
                return ['deleted' => 0, 'errors' => 1, 'error' => 'mpu_abort_failed'];
            }
        }

        return ['deleted' => 0, 'errors' => 0, 'error' => null];
    }

    private function findSession(string $id, ?string $tenantId): ?FormUploadSession
    {
        $query = FormUploadSession::query()->whereKey($id);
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

    private function requireSession(Model $record): FormUploadSession
    {
        if (! $record instanceof FormUploadSession) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormUploadSession::class.'.');
        }

        return $record;
    }

    private function logCleanupFailure(string $sessionId, int $errorCount, ?string $errorCode): void
    {
        try {
            if ($this->resolveContainer()->bound('log')) {
                Log::warning('Skipping upload session privacy deletion because artifact cleanup failed.', [
                    'resource' => self::RESOURCE_NAME,
                    'session_id' => $sessionId,
                    'file_errors' => $errorCount,
                    'error' => $errorCode,
                ]);
            }
        } catch (Throwable) {
            // Logging failures must not alter the skip-on-cleanup-error safety guarantee.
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
