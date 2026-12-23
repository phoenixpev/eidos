<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormSubmissionExport;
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
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class SubmissionExportsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_submission_exports';

    private const ANONYMISED_REQUESTER = 'anonymised';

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
        $days = 7;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.export.prune_after_days', 7);
            if (is_int($raw) && $raw >= 0) {
                $days = $raw;
            } elseif (is_numeric($raw) && (int) $raw >= 0) {
                $days = (int) $raw;
            }
        }

        return RetentionPolicy::days($days)->from(RetentionAnchor::createdAt());
    }

    public function supportsAnonymise(): bool
    {
        return true;
    }

    /**
     * @return Builder<FormSubmissionExport>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormSubmissionExport> $query */
        $query = FormSubmissionExport::query()->withoutGlobalScope('tenant');

        if ($tenantId !== null) {
            $normalized = TenantContext::normalize($tenantId);
            if ($normalized !== null) {
                $query->where('tenant_id', $normalized);
            } else {
                $query->whereNull('tenant_id');
            }
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where(static function (Builder $nested): void {
                $nested->where('requested_by_id', '!=', self::ANONYMISED_REQUESTER)
                    ->orWhereNotNull('path')
                    ->orWhere('status', '!=', FormSubmissionExport::STATUS_EXPIRED);
            });
        }

        $now = CarbonImmutable::now('UTC');
        $anchor = $policy->getAnchor(RetentionAnchor::createdAt());
        $column = $anchor->column === RetentionAnchor::UPDATED_AT ? 'updated_at' : 'created_at';

        $query->where(static function (Builder $scope) use ($now, $column, $cutoff): void {
            $scope->where(static function (Builder $expired) use ($now): void {
                $expired->whereNotNull('expires_at')->where('expires_at', '<=', $now);
            })->orWhere($column, '<=', $cutoff);
        });

        return $query;
    }

    /**
     * @return iterable<StoredFileRef>
     */
    public function files(Model $record): iterable
    {
        if (! $record instanceof FormSubmissionExport) {
            return [];
        }

        if ($record->path === null || trim($record->path) === '' || str_contains($record->path, "\0") || str_contains($record->path, '..')) {
            return [];
        }

        $disk = $record->disk !== null && trim($record->disk) !== ''
            ? trim($record->disk)
            : $this->exportDisk();

        return [
            new StoredFileRef(
                disk: $disk,
                path: trim($record->path),
                fieldPath: 'path',
                sizeBytes: $record->byte_size,
            ),
        ];
    }

    public function delete(Model $record): void
    {
        $export = $this->requireExport($record);

        $fileResult = $this->deleteFiles($this->files($export));
        if ($fileResult['errors'] > 0) {
            $this->logFileDeleteFailure($export->id, $fileResult['errors']);

            throw new RuntimeException("Failed to delete {$fileResult['errors']} export file(s) for submission export [{$export->id}].");
        }

        DB::transaction(function () use ($export): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $export->id,
                $export->tenant_id,
            );
            $export->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        unset($plan);
        $export = $this->requireExport($record);

        $fileResult = $this->deleteFiles($this->files($export));
        if ($fileResult['errors'] > 0) {
            $this->logFileDeleteFailure($export->id, $fileResult['errors']);

            throw new RuntimeException("Failed to delete {$fileResult['errors']} export file(s) while anonymising submission export [{$export->id}].");
        }

        DB::transaction(function () use ($export): void {
            $export->forceFill([
                'requested_by_id' => self::ANONYMISED_REQUESTER,
                'filters' => null,
                'status' => FormSubmissionExport::STATUS_EXPIRED,
                'disk' => null,
                'path' => null,
                'byte_size' => null,
                'error' => null,
            ])->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $export->id,
                $export->tenant_id,
            );
        });
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void
    {
        unset($paths);
        $this->anonymise($record, AnonymisationPlan::make($anonymiser));
    }

    public function legalHoldKey(Model $record): LegalHoldSubjectRef
    {
        $export = $this->requireExport($record);
        $hashes = [];

        if ($export->requested_by_id !== '' && $export->requested_by_id !== self::ANONYMISED_REQUESTER) {
            $hashes[] = [
                'type' => SubjectIdentifierType::UserId->value,
                'hash' => $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $export->requested_by_id),
            ];
        }

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($export->tenant_id),
            formKey: $export->form_key,
            submissionId: null,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $export->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable((new FormSubmissionExport)->getTable())) {
            /** @var LazyCollection<int, PrivacyRecordRef> $empty */
            $empty = new LazyCollection([]);

            return $empty;
        }

        $hashes = $this->resolveNormalizer()->hashesForIdentity($subject);
        $normalizedTenant = TenantContext::normalize($subject->tenantId());
        $userType = $subject->userType();
        $userId = $subject->userId();

        /** @var array<string, array{role: 'subject'|'mention', fieldPaths: list<string>, matchedBy: string}> $matches */
        $matches = [];

        foreach ($index->groupedByRecord(self::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            $matches[$entry['recordId']] = [
                'role' => $entry['role'],
                'fieldPaths' => $entry['fieldPaths'],
                'matchedBy' => 'index',
            ];
        }

        if ($userType !== null && $userId !== null) {
            $requesterQuery = FormSubmissionExport::query()
                ->withoutGlobalScope('tenant')
                ->where('requested_by_type', $userType)
                ->where('requested_by_id', $userId);
            if ($normalizedTenant !== null) {
                $requesterQuery->where('tenant_id', $normalizedTenant);
            } else {
                $requesterQuery->whereNull('tenant_id');
            }

            foreach ($requesterQuery->get(['id']) as $row) {
                $matches[$row->id] = [
                    'role' => 'subject',
                    'fieldPaths' => [],
                    'matchedBy' => 'requester',
                ];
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
                $query = FormSubmissionExport::query()
                    ->withoutGlobalScope('tenant')
                    ->whereIn('id', $idChunk)
                    ->orderBy('id');
                if ($normalizedTenant !== null) {
                    $query->where('tenant_id', $normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->get(['id', 'tenant_id', 'form_key', 'path', 'byte_size']) as $row) {
                    $match = $matches[$row->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    $hasFile = $row->path !== null && $row->path !== '';

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $row->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $row->tenant_id,
                        formKey: $row->form_key,
                        fileCount: $hasFile ? 1 : 0,
                        fileBytes: $hasFile ? ($row->byte_size ?? 0) : 0,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $row = $this->findExport($ref->recordId, $ref->tenantId);
        if ($row === null) {
            return;
        }

        $writer->addJson("submission_exports/{$row->id}.json", [
            'id' => $row->id,
            'form_key' => $row->form_key,
            'format' => $row->format,
            'status' => $row->status,
            'row_count' => $row->row_count,
            'byte_size' => $row->byte_size,
            'completed_at' => $row->completed_at?->toIso8601String(),
            'expires_at' => $row->expires_at?->toIso8601String(),
            'created_at' => $row->created_at?->utc()->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        $action = $ref->role === 'mention' || $strategy === ErasureStrategy::Anonymise
            ? 'anonymise'
            : 'delete';

        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: $action,
            fieldPaths: $ref->matchedFieldPaths,
            fileCount: $ref->fileCount,
            fileBytes: $ref->fileBytes,
            tenantId: $ref->tenantId,
            formKey: $ref->formKey,
            matchedBy: $ref->matchedBy,
        );
    }

    public function erase(ErasurePlanItem $item): ErasureOutcome
    {
        if ($item->action === 'withheld') {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
        }

        $export = $this->findExport($item->recordId, $item->tenantId);
        if ($export === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        $fileResult = $this->deleteFiles($this->files($export));
        if ($fileResult['errors'] > 0) {
            $this->logFileDeleteFailure($export->id, $fileResult['errors']);

            return new ErasureOutcome(
                resource: self::RESOURCE_NAME,
                recordId: $export->id,
                status: 'failed',
                filesDeleted: $fileResult['deleted'],
                fileErrors: $fileResult['errors'],
                error: 'file_delete_failed',
            );
        }

        if ($item->action === 'anonymise' || $item->action === 'purge_fields') {
            DB::transaction(function () use ($export): void {
                $export->forceFill([
                    'requested_by_id' => self::ANONYMISED_REQUESTER,
                    'filters' => null,
                    'status' => FormSubmissionExport::STATUS_EXPIRED,
                    'disk' => null,
                    'path' => null,
                    'byte_size' => null,
                    'error' => null,
                ])->save();

                $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                    self::RESOURCE_NAME,
                    $export->id,
                    $export->tenant_id,
                );
            });

            return new ErasureOutcome(
                resource: self::RESOURCE_NAME,
                recordId: $export->id,
                status: 'anonymised',
                filesDeleted: $fileResult['deleted'],
                fileErrors: 0,
            );
        }

        DB::transaction(function () use ($export): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $export->id,
                $export->tenant_id,
            );
            $export->delete();
        });

        return new ErasureOutcome(
            resource: self::RESOURCE_NAME,
            recordId: $export->id,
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

    private function findExport(string $id, ?string $tenantId): ?FormSubmissionExport
    {
        $query = FormSubmissionExport::query()->withoutGlobalScope('tenant')->whereKey($id);
        if ($tenantId !== null) {
            $query->where('tenant_id', TenantContext::normalize($tenantId));
        } else {
            $query->whereNull('tenant_id');
        }

        $row = $query->first();

        return $row instanceof FormSubmissionExport ? $row : null;
    }

    private function requireExport(Model $record): FormSubmissionExport
    {
        if (! $record instanceof FormSubmissionExport) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormSubmissionExport::class.'.');
        }

        return $record;
    }

    private function exportDisk(): string
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return 'local';
        }

        $configured = $container->make('config')->get('form-builder.export.disk', 'local');

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : 'local';
    }

    private function logFileDeleteFailure(string $exportId, int $errorCount): void
    {
        try {
            if ($this->resolveContainer()->bound('log')) {
                Log::warning('Skipping submission export mutation because file deletion failed.', [
                    'resource' => self::RESOURCE_NAME,
                    'export_id' => $exportId,
                    'file_errors' => $errorCount,
                ]);
            }
        } catch (Throwable) {
            // Logging failures must not mask the skip-on-file-error safety guarantee.
        }
    }

    private function resolveNormalizer(): SubjectNormalizer
    {
        if ($this->normalizer !== null) {
            return $this->normalizer;
        }

        $container = $this->resolveContainer();

        return $container->bound(SubjectNormalizer::class)
            ? $container->make(SubjectNormalizer::class)
            : new SubjectNormalizer($container);
    }

    private function resolvePrivacyManager(): PrivacyManager
    {
        if ($this->privacy !== null) {
            return $this->privacy;
        }

        $container = $this->resolveContainer();

        return $container->bound(PrivacyManager::class)
            ? $container->make(PrivacyManager::class)
            : new PrivacyManager($container);
    }

    private function resolveContainer(): Container
    {
        return IlluminateContainer::getInstance();
    }
}
