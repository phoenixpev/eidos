<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormGeneratedDocument;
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
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Throwable;

final class GeneratedDocumentsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const string RESOURCE_NAME = 'form_generated_documents';

    public function __construct(
        private readonly ?SubjectNormalizer $normalizer = null,
        private readonly ?PrivacyManager $privacy = null,
        ?Container $container = null,
    ) {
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
        $days = 365;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.documents.retention_days', 365);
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
     * @return Builder<FormGeneratedDocument>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormGeneratedDocument> $query */
        $query = FormGeneratedDocument::query()->withoutTenantScope();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        $anchor = $policy->getAnchor(RetentionAnchor::createdAt());
        $column = $anchor->column === RetentionAnchor::UPDATED_AT ? 'updated_at' : 'created_at';
        $query->where($column, '<=', $cutoff);

        return $query;
    }

    /**
     * @return iterable<StoredFileRef>
     */
    public function files(Model $record): iterable
    {
        $document = $this->requireDocument($record);
        if (is_string($document->disk) && $document->disk !== '' && is_string($document->path) && $document->path !== '') {
            yield new StoredFileRef(
                disk: $document->disk,
                path: $document->path,
                fieldPath: null,
                originalName: $document->filename,
                mimeType: $document->mime,
                sizeBytes: $document->size_bytes,
            );
        }
    }

    public function delete(Model $record): void
    {
        $document = $this->requireDocument($record);
        $this->deleteStoredFile($document);

        DB::transaction(function () use ($document): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $document->id,
                $document->tenant_id,
            );
            $document->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $document = $this->requireDocument($record);
        $this->deleteStoredFile($document);

        DB::transaction(function () use ($document): void {
            $document->disk = null;
            $document->path = null;
            $document->size_bytes = null;
            $document->sha256 = null;
            $document->error = null;
            $document->status = FormGeneratedDocument::STATUS_FAILED;
            $document->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $document->id,
                $document->tenant_id,
            );
        });
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void
    {
        $this->anonymise($record, AnonymisationPlan::make($anonymiser));
    }

    public function legalHoldKey(Model $record): LegalHoldSubjectRef
    {
        $document = $this->requireDocument($record);

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($document->tenant_id),
            formKey: null,
            submissionId: $document->submission_id,
            subjectHashes: [],
            resource: self::RESOURCE_NAME,
            recordId: $document->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormGeneratedDocument::configuredTable())) {
            /** @var LazyCollection<int, PrivacyRecordRef> $empty */
            $empty = new LazyCollection([]);

            return $empty;
        }

        $hashes = $this->resolveNormalizer()->hashesForIdentity($subject);
        $normalizedTenant = TenantContext::normalize($subject->tenantId());

        /** @var array<string, array{role: 'subject'|'mention', fieldPaths: list<string>, matchedBy: string}> $matches */
        $matches = [];

        foreach ($index->groupedByRecord(self::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            $matches[$entry['recordId']] = [
                'role' => $entry['role'],
                'fieldPaths' => $entry['fieldPaths'],
                'matchedBy' => 'index',
            ];
        }

        $submissionIds = [];
        foreach ($index->groupedByRecord(SubmissionsPrivacyResource::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            if ($entry['role'] === 'subject' && $entry['recordId'] !== '') {
                $submissionIds[] = $entry['recordId'];
            }
        }
        $submissionIds = array_values(array_unique($submissionIds));

        if ($submissionIds !== []) {
            foreach (array_chunk($submissionIds, 500) as $chunk) {
                $query = FormGeneratedDocument::query()
                    ->withoutTenantScope()
                    ->whereIn('submission_id', $chunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['submission_id'],
                            'matchedBy' => 'submission_id',
                        ];
                    }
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
                $query = FormGeneratedDocument::query()
                    ->withoutTenantScope()
                    ->whereIn('id', $idChunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->lazyById(200) as $doc) {
                    $match = $matches[$doc->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $doc->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $doc->tenant_id,
                        formKey: null,
                        submissionId: $doc->submission_id,
                        fileCount: $doc->isCompleted() ? 1 : 0,
                        fileBytes: $doc->size_bytes ?? 0,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $doc = $this->findDocument($ref->recordId, $ref->tenantId);
        if ($doc === null) {
            return;
        }

        $writer->addJson("generated_documents/{$doc->id}.json", [
            'id' => $doc->id,
            'submission_id' => $doc->submission_id,
            'envelope_id' => $doc->envelope_id,
            'template_key' => $doc->template_key,
            'kind' => $doc->kind,
            'revision' => $doc->revision,
            'format' => $doc->format,
            'filename' => $doc->filename,
            'size_bytes' => $doc->size_bytes,
            'sha256' => $doc->sha256,
            'status' => $doc->status,
            'generated_at' => $doc->generated_at?->toIso8601String(),
        ]);

        if ($doc->isCompleted() && $doc->disk !== null && $doc->path !== null) {
            $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '-', $doc->filename) ?: "{$doc->id}.{$doc->format}";
            $writer->addFileFromDisk($doc->disk, $doc->path, "generated_documents/files/{$doc->id}-{$safeName}");
        }
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'delete',
            fieldPaths: $ref->matchedFieldPaths,
            fileCount: $ref->fileCount,
            fileBytes: $ref->fileBytes,
            tenantId: $ref->tenantId,
            formKey: $ref->formKey,
            matchedBy: $ref->matchedBy,
            submissionId: $ref->submissionId,
        );
    }

    public function erase(ErasurePlanItem $item): ErasureOutcome
    {
        if ($item->action === 'withheld') {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
        }

        $doc = $this->findDocument($item->recordId, $item->tenantId);
        if ($doc === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, $item->action === 'anonymise' ? 'anonymised' : 'deleted');
        }

        $hadFile = $doc->isCompleted();
        $deletedFiles = 0;
        $fileErrors = 0;

        if ($hadFile) {
            if ($this->deleteStoredFile($doc)) {
                $deletedFiles = 1;
            } else {
                $fileErrors = 1;
            }
        }

        if ($item->action === 'anonymise') {
            $this->anonymise($doc, AnonymisationPlan::make(Anonymiser::null()));

            return new ErasureOutcome(self::RESOURCE_NAME, $doc->id, 'anonymised', $deletedFiles, $fileErrors);
        }

        $this->delete($doc);

        return new ErasureOutcome(self::RESOURCE_NAME, $doc->id, 'deleted', $deletedFiles, $fileErrors);
    }

    private function deleteStoredFile(FormGeneratedDocument $document): bool
    {
        $disk = $document->disk;
        $path = $document->path;
        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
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

    /**
     * @param  Builder<FormGeneratedDocument>  $query
     */
    private function applyTenantFilter(Builder $query, ?string $normalizedTenant): void
    {
        $normalizedTenant !== null
            ? $query->where('tenant_id', $normalizedTenant)
            : $query->whereNull('tenant_id');
    }

    private function findDocument(string $id, ?string $tenantId): ?FormGeneratedDocument
    {
        if (! Schema::hasTable(FormGeneratedDocument::configuredTable())) {
            return null;
        }

        return FormGeneratedDocument::query()
            ->forTenant($tenantId)
            ->whereKey($id)
            ->first();
    }

    private function requireDocument(Model $record): FormGeneratedDocument
    {
        if (! $record instanceof FormGeneratedDocument) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormGeneratedDocument::class.'.');
        }

        return $record;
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
