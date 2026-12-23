<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Events\SubmissionDeleted;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\ErasureOutcome;
use Eidos\Forms\Privacy\Dsr\ErasurePlanItem;
use Eidos\Forms\Privacy\Dsr\PrivacyRecordRef;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\PrivacyConfig;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\LegalHoldSubjectRef;
use Eidos\Forms\Privacy\Retention\RetentionAnchor;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Retention\StoredFileRef;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Schema\History\ArchivedSchema;
use Eidos\Forms\Schema\History\SchemaArchive;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class SubmissionsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_submissions';

    /** @var array<string, ArchivedSchema> */
    private array $archivedSchemaCache = [];

    public function __construct(
        private readonly ?SchemaArchiveContract $schemaArchive = null,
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

    public function defaultPolicy(): ?RetentionPolicy
    {
        return null;
    }

    public function supportsAnonymise(): bool
    {
        return true;
    }

    /**
     * @return Builder<FormSubmission>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormSubmission> $query */
        $query = FormSubmission::query()
            ->withoutGlobalScope('tenant')
            ->withTrashed();

        if ($tenantId !== null) {
            $normalized = TenantContext::normalize($tenantId);
            if ($normalized !== null) {
                $query->where($query->getModel()->qualifyColumn('tenant_id'), $normalized);
            } else {
                $query->whereNull($query->getModel()->qualifyColumn('tenant_id'));
            }
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->whereNull($query->getModel()->qualifyColumn('anonymised_at'));
        }

        $statuses = $policy->getStatuses();
        if ($statuses !== []) {
            $query->whereIn($query->getModel()->qualifyColumn('status'), $statuses);
        }

        $anchor = $policy->getAnchor(RetentionAnchor::createdAt());
        $now = CarbonImmutable::now();

        $query->where(function (Builder $scope) use ($anchor, $cutoff, $now): void {
            $dueColumn = $scope->getModel()->qualifyColumn('retention_due_at');

            $scope->where(static function (Builder $due) use ($dueColumn, $now): void {
                $due->whereNotNull($dueColumn)
                    ->where($dueColumn, '<=', $now);
            })->orWhere(function (Builder $byAnchor) use ($dueColumn, $anchor, $cutoff): void {
                $byAnchor->whereNull($dueColumn);
                $this->applyAnchorCutoff($byAnchor, $anchor, $cutoff);
            });
        });

        return $query;
    }

    /**
     * @return iterable<StoredFileRef>
     */
    public function files(Model $record): iterable
    {
        if (! $record instanceof FormSubmission) {
            return [];
        }

        $refs = [];
        $seen = [];
        $payload = $record->getAttribute('payload');
        if (is_array($payload)) {
            $this->collectFileRefs($payload, '', $refs, $seen);
        }

        $meta = $record->getAttribute('meta');
        if (is_array($meta) && isset($meta['files']) && is_array($meta['files'])) {
            $this->collectFileRefs($meta['files'], 'meta.files', $refs, $seen);
        }

        return $refs;
    }

    public function delete(Model $record): void
    {
        $submission = $this->requireSubmission($record);

        $fileResult = $this->deleteFiles($this->files($submission));
        if ($fileResult['errors'] > 0) {
            $this->logFileDeleteFailure($submission->id, $fileResult['errors']);

            throw new RuntimeException("Failed to delete {$fileResult['errors']} stored file(s) for submission [{$submission->id}].");
        }

        $this->hardDeleteSubmission($submission);
    }

    public function deleteWithoutFiles(Model $record): void
    {
        $submission = $this->requireSubmission($record);
        $this->hardDeleteSubmission($submission);
    }

    /**
     * @return iterable<StoredFileRef>
     */
    public function filesForAnonymise(Model $record, AnonymisationPlan $plan): iterable
    {
        $submission = $this->requireSubmission($record);
        $archivedSchema = $this->findArchivedSchema($submission->schema_hash);
        $targetFields = $this->resolveAnonymisationTargets($submission, $archivedSchema, $plan);

        return $this->filterFileRefsForPaths(
            $this->normalizeFileList($this->files($submission)),
            array_keys($targetFields),
        );
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $submission = $this->requireSubmission($record);
        $result = $this->performAnonymise($submission, $plan);
        if ($result['fileErrors'] > 0) {
            throw new RuntimeException("Failed to delete {$result['fileErrors']} stored file(s) while anonymising submission [{$submission->id}].");
        }
    }

    public function anonymiseWithoutFiles(Model $record, AnonymisationPlan $plan): void
    {
        $submission = $this->requireSubmission($record);
        $this->performAnonymise($submission, $plan, deleteFiles: false);
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void
    {
        $submission = $this->requireSubmission($record);
        $result = $this->performPurgeFields($submission, $paths, $anonymiser);
        if ($result['fileErrors'] > 0) {
            throw new RuntimeException("Failed to delete {$result['fileErrors']} stored file(s) while purging fields on submission [{$submission->id}].");
        }
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFieldsWithoutFiles(Model $record, array $paths, Anonymiser $anonymiser): void
    {
        $submission = $this->requireSubmission($record);
        $this->performPurgeFields($submission, $paths, $anonymiser, deleteFiles: false);
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFieldsWithPlan(Model $record, array $paths, AnonymisationPlan $plan, bool $deleteFiles = true): void
    {
        $submission = $this->requireSubmission($record);
        $result = $this->performPurgeFields($submission, $paths, $plan->defaultAnonymiser(), $deleteFiles, $plan);
        if ($deleteFiles && $result['fileErrors'] > 0) {
            throw new RuntimeException("Failed to delete {$result['fileErrors']} stored file(s) while purging fields on submission [{$submission->id}].");
        }
    }

    public function legalHoldKey(Model $record): LegalHoldSubjectRef
    {
        $submission = $this->requireSubmission($record);
        $normalizedTenant = TenantContext::normalize($submission->tenant_id);
        $normalizer = $this->resolveNormalizer();
        $seen = [];
        $hashes = [];

        $addHash = static function (string $type, string $hash) use (&$seen, &$hashes): void {
            if ($type === '' || $hash === '') {
                return;
            }
            $key = $type.'|'.$hash;
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $hashes[] = ['type' => $type, 'hash' => $hash];
            }
        };

        if ($submission->guest_email !== null && trim($submission->guest_email) !== '') {
            $addHash(
                SubjectIdentifierType::Email->value,
                $normalizer->hash(SubjectIdentifierType::Email->value, $submission->guest_email),
            );
        }

        if ($submission->guest_email_hash !== null && $submission->guest_email_hash !== '') {
            $addHash('guest_email', $submission->guest_email_hash);
        }

        if ($submission->submitter_id !== null && trim($submission->submitter_id) !== '') {
            $addHash(
                SubjectIdentifierType::UserId->value,
                $normalizer->hash(SubjectIdentifierType::UserId->value, $submission->submitter_id),
            );
        }

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $submission->form_key,
            submissionId: $submission->id,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $submission->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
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

        $directQuery = FormSubmission::query()
            ->withoutGlobalScope('tenant')
            ->withTrashed()
            ->withTransient();

        if ($normalizedTenant !== null) {
            $directQuery->where('tenant_id', $normalizedTenant);
        } else {
            $directQuery->whereNull('tenant_id');
        }

        $guestEmailHashes = $this->computeGuestEmailHashes($subject);
        $userType = $subject->userType();
        $userId = $subject->userId();
        $hasUserRef = $userType !== null && $userId !== null;

        if ($hasUserRef || $guestEmailHashes !== []) {
            $emailChunks = $guestEmailHashes !== [] ? array_chunk($guestEmailHashes, 500) : [[]];
            foreach ($emailChunks as $chunkIndex => $hashChunk) {
                $chunkQuery = clone $directQuery;
                $includeUser = $hasUserRef && $chunkIndex === 0;
                $chunkQuery->where(static function (Builder $nested) use ($userType, $userId, $includeUser, $hashChunk): void {
                    if ($includeUser && $userType !== null && $userId !== null) {
                        $nested->orWhere(static function (Builder $userMatch) use ($userType, $userId): void {
                            $userMatch->where('submitter_type', $userType)
                                ->where('submitter_id', $userId);
                        });
                    }

                    if ($hashChunk !== []) {
                        $nested->orWhereIn('guest_email_hash', $hashChunk);
                    }
                });

                foreach ($chunkQuery->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => [],
                            'matchedBy' => 'direct',
                        ];
                    } else {
                        $matches[$row->id]['role'] = 'subject';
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
                $query = FormSubmission::query()
                    ->withoutGlobalScope('tenant')
                    ->withTrashed()
                    ->withTransient()
                    ->whereIn('id', $idChunk);

                if ($normalizedTenant !== null) {
                    $query->where('tenant_id', $normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $submission) {
                    $match = $matches[$submission->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    $fileRefs = $this->normalizeFileList($this->files($submission));
                    $fileBytes = $this->sumFileBytes($fileRefs);

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $submission->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $submission->tenant_id,
                        formKey: $submission->form_key,
                        submissionId: $submission->id,
                        fileCount: count($fileRefs),
                        fileBytes: $fileBytes,
                        matchedBy: $match['matchedBy'],
                        metadata: ['reference' => $submission->reference],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $submission = $this->findSubmission($ref->recordId, $ref->tenantId);
        if ($submission === null) {
            return;
        }

        $archivedSchema = $this->findArchivedSchema($submission->schema_hash);
        $historicalLabels = $archivedSchema !== null
            ? $this->extractHistoricalLabels($archivedSchema)
            : [];

        $payload = $submission->getAttribute('payload');
        $safePayload = is_array($payload) ? $payload : [];
        $reference = $this->sanitizeSegment($submission->reference !== '' ? $submission->reference : $submission->id);

        $writer->addJson("submissions/{$reference}.json", [
            'id' => $submission->id,
            'reference' => $submission->reference,
            'form_key' => $submission->form_key,
            'form_version' => $submission->form_version,
            'schema_hash' => $submission->schema_hash,
            'status' => $submission->status,
            'processing_status' => $submission->processing_status,
            'locale' => $submission->locale,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'anonymised_at' => $submission->anonymised_at?->toIso8601String(),
            'labels' => $historicalLabels,
            'values' => $safePayload,
        ]);

        foreach ($this->files($submission) as $index => $fileRef) {
            $fieldDir = $this->sanitizeArchivePathSegment($fileRef->fieldPath ?? 'files');
            $filename = $this->sanitizeSegment($fileRef->originalName ?? basename($fileRef->path));
            if ($filename === '') {
                $filename = "file-{$index}";
            }

            $writer->addFileFromDisk(
                $fileRef->disk,
                $fileRef->path,
                "uploads/{$reference}/{$fieldDir}/{$filename}",
            );
        }
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        $submission = $this->findSubmission($ref->recordId, $ref->tenantId);

        if ($ref->role === 'mention') {
            $fileRefs = $submission !== null
                ? $this->filterFileRefsForPaths($this->normalizeFileList($this->files($submission)), $ref->matchedFieldPaths)
                : [];

            return new ErasurePlanItem(
                resource: self::RESOURCE_NAME,
                recordId: $ref->recordId,
                role: 'mention',
                action: 'purge_fields',
                fieldPaths: $ref->matchedFieldPaths,
                fileCount: count($fileRefs),
                fileBytes: $this->sumFileBytes($fileRefs),
                tenantId: $ref->tenantId,
                formKey: $ref->formKey ?? $submission?->form_key,
                matchedBy: $ref->matchedBy,
            );
        }

        $effectiveStrategy = $submission !== null
            ? $this->resolveFormErasureStrategy($submission, $strategy)
            : $strategy;

        $fileRefs = $submission !== null ? $this->normalizeFileList($this->files($submission)) : [];
        $fileBytes = $this->sumFileBytes($fileRefs);

        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: 'subject',
            action: $effectiveStrategy === ErasureStrategy::Anonymise ? 'anonymise' : 'delete',
            fieldPaths: $ref->matchedFieldPaths,
            fileCount: count($fileRefs),
            fileBytes: $fileBytes,
            tenantId: $ref->tenantId,
            formKey: $ref->formKey ?? $submission?->form_key,
            matchedBy: $ref->matchedBy,
        );
    }

    public function erase(ErasurePlanItem $item): ErasureOutcome
    {
        if ($item->action === 'withheld') {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
        }

        $submission = $this->findSubmission($item->recordId, $item->tenantId);
        if ($submission === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        if ($item->action === 'purge_fields') {
            $result = $this->performPurgeFields($submission, $item->fieldPaths, Anonymiser::null());
            if ($result['fileErrors'] > 0) {
                return new ErasureOutcome(
                    resource: self::RESOURCE_NAME,
                    recordId: $submission->id,
                    status: 'failed',
                    filesDeleted: $result['filesDeleted'],
                    fileErrors: $result['fileErrors'],
                    error: 'file_delete_failed',
                );
            }

            return new ErasureOutcome(
                resource: self::RESOURCE_NAME,
                recordId: $submission->id,
                status: 'fields_purged',
                filesDeleted: $result['filesDeleted'],
                fileErrors: 0,
            );
        }

        if ($item->action === 'anonymise') {
            $defaultAnonymiser = $this->resolveDefaultAnonymiser();
            $result = $this->performAnonymise($submission, AnonymisationPlan::make($defaultAnonymiser));
            if ($result['fileErrors'] > 0) {
                return new ErasureOutcome(
                    resource: self::RESOURCE_NAME,
                    recordId: $submission->id,
                    status: 'failed',
                    filesDeleted: $result['filesDeleted'],
                    fileErrors: $result['fileErrors'],
                    error: 'file_delete_failed',
                );
            }

            return new ErasureOutcome(
                resource: self::RESOURCE_NAME,
                recordId: $submission->id,
                status: 'anonymised',
                filesDeleted: $result['filesDeleted'],
                fileErrors: 0,
                erasedSubmissionIds: [$submission->id],
            );
        }

        $fileResult = $this->deleteFiles($this->files($submission));
        if ($fileResult['errors'] > 0) {
            $this->logFileDeleteFailure($submission->id, $fileResult['errors']);

            return new ErasureOutcome(
                resource: self::RESOURCE_NAME,
                recordId: $submission->id,
                status: 'failed',
                filesDeleted: $fileResult['deleted'],
                fileErrors: $fileResult['errors'],
                error: 'file_delete_failed',
            );
        }

        $this->hardDeleteSubmission($submission);

        return new ErasureOutcome(
            resource: self::RESOURCE_NAME,
            recordId: $submission->id,
            status: 'deleted',
            filesDeleted: $fileResult['deleted'],
            fileErrors: 0,
            erasedSubmissionIds: [$submission->id],
        );
    }

    /**
     * @return array{filesDeleted: int, fileErrors: int}
     */
    private function performAnonymise(FormSubmission $submission, AnonymisationPlan $plan, bool $deleteFiles = true): array
    {
        $archivedSchema = $this->findArchivedSchema($submission->schema_hash);
        $rawPayload = $submission->getAttribute('payload');
        /** @var array<string, mixed> $payload */
        $payload = is_array($rawPayload) ? $rawPayload : [];

        $targetFields = $this->resolveAnonymisationTargets($submission, $archivedSchema, $plan);
        $fileResult = ['deleted' => 0, 'errors' => 0];
        if ($deleteFiles) {
            $fileRefs = $this->filterFileRefsForPaths($this->normalizeFileList($this->files($submission)), array_keys($targetFields));
            $fileResult = $this->deleteFiles($fileRefs);
            if ($fileResult['errors'] > 0) {
                $this->logFileDeleteFailure($submission->id, $fileResult['errors']);

                return [
                    'filesDeleted' => $fileResult['deleted'],
                    'fileErrors' => $fileResult['errors'],
                ];
            }
        }

        $purgedPaths = $this->existingPurgedFields($submission);
        $privacy = $this->resolvePrivacyManager();

        foreach ($targetFields as $path => $category) {
            $anonymiser = $plan->forField($path);
            if ($anonymiser->mode === Anonymiser::MODE_NULL && $category !== null) {
                $custom = $privacy->getAnonymiserForCategory($category);
                if ($custom !== null) {
                    $anonymiser = Anonymiser::custom(static fn (mixed $value, ?PiiCategoryContract $_): mixed => $custom($value));
                }
            }

            $concretePaths = $this->expandPayloadPaths($payload, $path);
            foreach ($concretePaths as $concretePath) {
                $current = PathResolver::get($payload, $concretePath);
                $replacement = $anonymiser->apply($current, $category);

                if ($replacement === null) {
                    PathResolver::forget($payload, $concretePath);
                } else {
                    PathResolver::set($payload, $concretePath, $replacement);
                }

                $purgedPaths[] = $concretePath;
            }

            if ($concretePaths === [] && ! str_contains($path, '*')) {
                $purgedPaths[] = $path;
            }
        }

        $rawMeta = $submission->getAttribute('meta');
        /** @var array<string, mixed> $meta */
        $meta = is_array($rawMeta) ? $rawMeta : [];
        unset($meta['ip'], $meta['ip_address'], $meta['ip_hash'], $meta['user_agent']);

        $purgedPaths = $this->uniqueSortedStrings($purgedPaths);
        $tenantId = $submission->tenant_id;
        $submissionId = $submission->id;

        DB::transaction(function () use ($submission, $payload, $meta, $purgedPaths, $tenantId, $submissionId): void {
            $submission->forceFill([
                'payload' => $payload,
                'display_snapshot' => null,
                'index_data' => null,
                'search_text' => null,
                'guest_email' => null,
                'guest_email_hash' => null,
                'submitter_type' => null,
                'submitter_id' => null,
                'meta' => $meta,
                'anonymised_at' => CarbonImmutable::now(),
                'retention_due_at' => null,
                'privacy_purged_fields' => $purgedPaths,
            ])->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(self::RESOURCE_NAME, $submissionId, $tenantId);
        });

        return [
            'filesDeleted' => $fileResult['deleted'],
            'fileErrors' => 0,
        ];
    }

    /**
     * @param  list<string>  $paths
     * @return array{filesDeleted: int, fileErrors: int}
     */
    private function performPurgeFields(
        FormSubmission $submission,
        array $paths,
        Anonymiser $anonymiser,
        bool $deleteFiles = true,
        ?AnonymisationPlan $plan = null,
    ): array {
        $cleanPaths = $this->uniqueSortedStrings($paths);
        if ($cleanPaths === []) {
            return ['filesDeleted' => 0, 'fileErrors' => 0];
        }

        $fileResult = ['deleted' => 0, 'errors' => 0];
        if ($deleteFiles) {
            $fileRefs = $this->filterFileRefsForPaths($this->normalizeFileList($this->files($submission)), $cleanPaths);
            $fileResult = $this->deleteFiles($fileRefs);
            if ($fileResult['errors'] > 0) {
                $this->logFileDeleteFailure($submission->id, $fileResult['errors']);

                return [
                    'filesDeleted' => $fileResult['deleted'],
                    'fileErrors' => $fileResult['errors'],
                ];
            }
        }

        $rawPayload = $submission->getAttribute('payload');
        /** @var array<string, mixed> $payload */
        $payload = is_array($rawPayload) ? $rawPayload : [];

        $rawDisplay = $submission->getAttribute('display_snapshot');
        /** @var array<string, mixed>|null $displaySnapshot */
        $displaySnapshot = is_array($rawDisplay) ? $rawDisplay : null;

        $rawIndex = $submission->getAttribute('index_data');
        /** @var array<string, mixed>|null $indexData */
        $indexData = is_array($rawIndex) ? $rawIndex : null;

        $purged = $this->existingPurgedFields($submission);
        $indexPathsToDelete = [];

        foreach ($cleanPaths as $path) {
            $pathAnonymiser = $plan !== null ? $plan->forField($path) : $anonymiser;
            $pathCategory = $plan?->categoryForField($path);

            if (str_contains($path, '*')) {
                $concretePaths = $this->expandPayloadPaths($payload, $path);
                foreach ($concretePaths as $concretePath) {
                    $replacement = $pathAnonymiser->apply(PathResolver::get($payload, $concretePath), $pathCategory);
                    if ($replacement === null) {
                        PathResolver::forget($payload, $concretePath);
                    } else {
                        PathResolver::set($payload, $concretePath, $replacement);
                    }

                    $purged[] = $concretePath;
                    $indexPathsToDelete[] = $concretePath;
                }

                if ($displaySnapshot !== null) {
                    foreach ($this->expandPayloadPaths($displaySnapshot, $path) as $snapshotPath) {
                        $indexPathsToDelete[] = $snapshotPath;
                    }
                    $displaySnapshot = PathResolver::forgetAtPaths($displaySnapshot, [$path]);
                }
                if ($indexData !== null) {
                    foreach ($this->expandPayloadPaths($indexData, $path) as $indexPath) {
                        $indexPathsToDelete[] = $indexPath;
                    }
                    $indexData = PathResolver::forgetAtPaths($indexData, [$path]);
                }
                $purged[] = $path;

                continue;
            }

            if (PathResolver::exists($payload, $path)) {
                $replacement = $pathAnonymiser->apply(PathResolver::get($payload, $path), $pathCategory);
                if ($replacement === null) {
                    PathResolver::forget($payload, $path);
                } else {
                    PathResolver::set($payload, $path, $replacement);
                }
            }

            if ($displaySnapshot !== null) {
                PathResolver::forget($displaySnapshot, $path);
            }

            if ($indexData !== null) {
                PathResolver::forget($indexData, $path);
            }

            $purged[] = $path;
            $indexPathsToDelete[] = $path;
        }

        $purged = $this->uniqueSortedStrings($purged);
        $indexPathsToDelete = $this->uniqueSortedStrings($indexPathsToDelete);

        DB::transaction(function () use ($submission, $payload, $displaySnapshot, $indexData, $purged, $indexPathsToDelete): void {
            $submission->forceFill([
                'payload' => $payload,
                'display_snapshot' => $displaySnapshot,
                'index_data' => $indexData,
                'search_text' => null,
                'privacy_purged_fields' => $purged,
            ])->save();

            $this->resolvePrivacyManager()->indexer()->deleteForFields(
                self::RESOURCE_NAME,
                $submission->id,
                $indexPathsToDelete,
                $submission->tenant_id,
            );
        });

        return [
            'filesDeleted' => $fileResult['deleted'],
            'fileErrors' => 0,
        ];
    }

    private function hardDeleteSubmission(FormSubmission $submission): void
    {
        $tenantId = $submission->tenant_id;
        $submissionId = $submission->id;

        DB::transaction(function () use ($submission, $tenantId, $submissionId): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(self::RESOURCE_NAME, $submissionId, $tenantId);
            $submission->forceDelete();
        });

        $this->dispatch(new SubmissionDeleted($submission, permanent: true));
    }

    /**
     * Resolve anonymisation targets prioritizing explicit plan entries and historical schema metadata.
     *
     * @return array<string, PiiCategoryContract|null>
     */
    private function resolveAnonymisationTargets(
        FormSubmission $submission,
        ?ArchivedSchema $archivedSchema,
        AnonymisationPlan $plan,
    ): array {
        /** @var array<string, PiiCategoryContract|null> $targets */
        $targets = [];

        foreach ($plan->paths() as $path) {
            $targets[$path] = $plan->categoryForField($path);
        }

        $archivedFieldPaths = [];
        if ($archivedSchema !== null) {
            $nodes = $archivedSchema->compiledSchema['nodes'] ?? null;
            if (is_array($nodes)) {
                $this->collectArchivedNodePrivacy($nodes, $archivedFieldPaths, $targets);
            }
        }

        if ($targets !== []) {
            return $targets;
        }

        $form = $this->resolveFormForSubmission($submission);
        if ($form !== null) {
            $container = $this->resolveContainer();
            $resolver = $container->bound(PrivacyDefaultsResolver::class)
                ? $container->make(PrivacyDefaultsResolver::class)
                : new PrivacyDefaultsResolver($container);

            $archivedLookup = $archivedFieldPaths !== [] ? array_fill_keys($archivedFieldPaths, true) : null;
            $this->collectLiveFormPiiTargets($form->resolvedSchema(), $resolver, null, [], $archivedLookup, $targets);
        }

        if ($targets === [] && $archivedFieldPaths !== []) {
            foreach ($archivedFieldPaths as $path) {
                $targets[$path] = null;
            }
        }

        return $targets;
    }

    /**
     * @param  array<int|string, mixed>  $nodes
     * @param  list<string>  $allFieldPaths
     * @param  array<string, PiiCategoryContract|null>  $targets
     */
    private function collectArchivedNodePrivacy(array $nodes, array &$allFieldPaths, array &$targets): void
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $nodeType = $node['nodeType'] ?? null;
            if ($nodeType === 'container') {
                $children = $node['children'] ?? null;
                if (is_array($children)) {
                    $this->collectArchivedNodePrivacy($children, $allFieldPaths, $targets);
                }

                $blocks = $node['blocks'] ?? null;
                if (is_array($blocks)) {
                    foreach ($blocks as $block) {
                        if (is_array($block) && isset($block['children']) && is_array($block['children'])) {
                            $this->collectArchivedNodePrivacy($block['children'], $allFieldPaths, $targets);
                        }
                    }
                }

                continue;
            }

            if ($nodeType !== 'field') {
                continue;
            }

            $path = $node['path'] ?? ($node['name'] ?? null);
            if (! is_string($path) || $path === '') {
                continue;
            }

            $allFieldPaths[] = $path;

            $privacyMeta = is_array($node['privacy'] ?? null) ? $node['privacy'] : null;
            $categories = $privacyMeta['categories'] ?? ($node['piiCategories'] ?? null);
            if (is_array($categories) && $categories !== []) {
                $category = null;
                foreach ($categories as $rawCategory) {
                    if (is_string($rawCategory) && $rawCategory !== '') {
                        try {
                            $category = $this->resolvePrivacyManager()->resolveCategory($rawCategory);
                            break;
                        } catch (InvalidArgumentException) {
                            // Ignore unknown historical category keys while still anonymising the field.
                        }
                    }
                }

                $targets[$path] = $category;
            } elseif ($privacyMeta !== null && ($privacyMeta['pii'] ?? false) === true) {
                $targets[$path] = null;
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  list<PiiCategoryContract>  $inheritedCategories
     * @param  array<string, true>|null  $archivedLookup
     * @param  array<string, PiiCategoryContract|null>  $targets
     */
    private function collectLiveFormPiiTargets(
        array $nodes,
        PrivacyDefaultsResolver $resolver,
        ?string $prefix,
        array $inheritedCategories,
        ?array $archivedLookup,
        array &$targets,
    ): void {
        foreach ($nodes as $node) {
            $effectiveInherited = $inheritedCategories;
            if ($node instanceof AbstractContainer) {
                if ($node->isNotPii()) {
                    $effectiveInherited = [];
                } elseif ($node->getPiiCategories() !== []) {
                    $effectiveInherited = $node->getPiiCategories();
                }
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                foreach ($node->getBlocks() as $block) {
                    $this->collectLiveFormPiiTargets(
                        nodes: $block->getSchema(),
                        resolver: $resolver,
                        prefix: "{$containerPath}.*.{$node->getDataKey()}",
                        inheritedCategories: $effectiveInherited,
                        archivedLookup: $archivedLookup,
                        targets: $targets,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $this->collectLiveFormPiiTargets(
                    nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                    resolver: $resolver,
                    prefix: "{$containerPath}.*",
                    inheritedCategories: $effectiveInherited,
                    archivedLookup: $archivedLookup,
                    targets: $targets,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectLiveFormPiiTargets(
                    nodes: $node->getChildren(),
                    resolver: $resolver,
                    prefix: $nextPrefix,
                    inheritedCategories: $effectiveInherited,
                    archivedLookup: $archivedLookup,
                    targets: $targets,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            if ($node instanceof AbstractField && $node->isNotPii()) {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if ($path === '') {
                continue;
            }

            if ($archivedLookup !== null && ! isset($archivedLookup[$path])) {
                continue;
            }

            $resolved = $resolver->resolve($node, [], $effectiveInherited);
            if ($resolved['categories'] !== [] || ($node instanceof AbstractField && $node->isSubjectIdentifier())) {
                $targets[$path] = $resolved['categories'][0] ?? null;
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function extractHistoricalLabels(ArchivedSchema $archivedSchema): array
    {
        $labels = [];
        $nodes = $archivedSchema->compiledSchema['nodes'] ?? null;
        if (is_array($nodes)) {
            $this->collectNodeLabels($nodes, $labels);
        }

        return $labels;
    }

    /**
     * @param  array<int|string, mixed>  $nodes
     * @param  array<string, string>  $labels
     */
    private function collectNodeLabels(array $nodes, array &$labels): void
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $nodeType = $node['nodeType'] ?? null;
            if ($nodeType === 'container') {
                if (isset($node['children']) && is_array($node['children'])) {
                    $this->collectNodeLabels($node['children'], $labels);
                }
                if (isset($node['blocks']) && is_array($node['blocks'])) {
                    foreach ($node['blocks'] as $block) {
                        if (is_array($block) && isset($block['children']) && is_array($block['children'])) {
                            $this->collectNodeLabels($block['children'], $labels);
                        }
                    }
                }

                continue;
            }

            $path = $node['path'] ?? ($node['name'] ?? null);
            $label = $node['label'] ?? null;
            if (is_string($path) && $path !== '' && is_string($label) && $label !== '') {
                $labels[$path] = $label;
            }
        }
    }

    /**
     * @param  Builder<FormSubmission>  $query
     */
    private function applyAnchorCutoff(Builder $query, RetentionAnchor $anchor, CarbonImmutable $cutoff): void
    {
        $model = $query->getModel();

        if ($anchor->isStatusEntered()) {
            $stageCol = $model->qualifyColumn('stage_entered_at');
            $updatedCol = $model->qualifyColumn('updated_at');

            $query->where($model->qualifyColumn('status'), $anchor->status)
                ->where(static function (Builder $nested) use ($stageCol, $updatedCol, $cutoff): void {
                    $nested->where($stageCol, '<=', $cutoff)
                        ->orWhere(static function (Builder $fallback) use ($stageCol, $updatedCol, $cutoff): void {
                            $fallback->whereNull($stageCol)
                                ->where($updatedCol, '<=', $cutoff);
                        });
                });

            return;
        }

        if ($anchor->column === RetentionAnchor::SUBMITTED_AT) {
            $submittedCol = $model->qualifyColumn('submitted_at');
            $createdCol = $model->qualifyColumn('created_at');

            $query->where(static function (Builder $nested) use ($submittedCol, $createdCol, $cutoff): void {
                $nested->where($submittedCol, '<=', $cutoff)
                    ->orWhere(static function (Builder $fallback) use ($submittedCol, $createdCol, $cutoff): void {
                        $fallback->whereNull($submittedCol)
                            ->where($createdCol, '<=', $cutoff);
                    });
            });

            return;
        }

        if ($anchor->column === RetentionAnchor::LAST_ACTIVITY) {
            $editedCol = $model->qualifyColumn('last_edited_at');
            $updatedCol = $model->qualifyColumn('updated_at');

            $query->where(static function (Builder $nested) use ($editedCol, $updatedCol, $cutoff): void {
                $nested->where($editedCol, '<=', $cutoff)
                    ->orWhere(static function (Builder $fallback) use ($editedCol, $updatedCol, $cutoff): void {
                        $fallback->whereNull($editedCol)
                            ->where($updatedCol, '<=', $cutoff);
                    });
            });

            return;
        }

        $column = $anchor->column === RetentionAnchor::UPDATED_AT ? 'updated_at' : 'created_at';
        $query->where($model->qualifyColumn($column), '<=', $cutoff);
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @param  list<StoredFileRef>  $refs
     * @param  array<string, true>  $seen
     */
    private function collectFileRefs(array $data, string $prefix, array &$refs, array &$seen): void
    {
        $disk = $data['disk'] ?? null;
        $rawPath = $data['path'] ?? ($data['storedPath'] ?? null);

        if (is_string($disk) && trim($disk) !== '' && is_string($rawPath) && trim($rawPath) !== '' && ! str_contains($rawPath, "\0")) {
            $cleanDisk = trim($disk);
            $cleanPath = trim($rawPath);
            $key = $cleanDisk."\0".$cleanPath;

            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $originalName = $this->firstNonEmptyString($data, ['originalName', 'original_name', 'name']);
                $mimeType = $this->firstNonEmptyString($data, ['mimeType', 'mime_type', 'mime']);
                $sizeBytes = $this->firstInt($data, ['sizeBytes', 'size_bytes', 'size']);

                $refs[] = new StoredFileRef(
                    disk: $cleanDisk,
                    path: $cleanPath,
                    fieldPath: $prefix !== '' ? $prefix : null,
                    originalName: $originalName,
                    mimeType: $mimeType,
                    sizeBytes: $sizeBytes,
                );
            }

            return;
        }

        foreach ($data as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            $nextPrefix = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            $this->collectFileRefs($value, $nextPrefix, $refs, $seen);
        }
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

    /**
     * @param  iterable<StoredFileRef>  $refs
     * @return list<StoredFileRef>
     */
    private function normalizeFileList(iterable $refs): array
    {
        $list = [];
        foreach ($refs as $ref) {
            $list[] = $ref;
        }

        return $list;
    }

    /**
     * @param  list<StoredFileRef>  $refs
     * @param  list<string>  $paths
     * @return list<StoredFileRef>
     */
    private function filterFileRefsForPaths(array $refs, array $paths): array
    {
        if ($paths === [] || $refs === []) {
            return [];
        }

        $matched = [];
        foreach ($refs as $ref) {
            if ($ref->fieldPath === null) {
                continue;
            }

            foreach ($paths as $pattern) {
                if ($this->pathMatchesPattern($ref->fieldPath, $pattern)) {
                    $matched[] = $ref;
                    break;
                }
            }
        }

        return $matched;
    }

    private function pathMatchesPattern(string $candidatePath, string $pattern): bool
    {
        if ($candidatePath === $pattern || str_starts_with($candidatePath, $pattern.'.')) {
            return true;
        }

        if (! str_contains($pattern, '*')) {
            return false;
        }

        $candidateSegments = explode('.', $candidatePath);
        $patternSegments = explode('.', $pattern);

        if (count($candidateSegments) < count($patternSegments)) {
            return false;
        }

        foreach ($patternSegments as $index => $segment) {
            if ($segment !== '*' && $segment !== $candidateSegments[$index]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function expandPayloadPaths(array $payload, string $pattern): array
    {
        if (! str_contains($pattern, '*')) {
            return PathResolver::exists($payload, $pattern) ? [$pattern] : [];
        }

        $matched = [];
        $this->expandSegments($payload, explode('.', $pattern), '', $matched);

        return $matched;
    }

    /**
     * @param  array<int|string, mixed>  $current
     * @param  list<string>  $segments
     * @param  list<string>  $matched
     */
    private function expandSegments(array $current, array $segments, string $prefix, array &$matched): void
    {
        $segment = array_shift($segments);
        if ($segment === null) {
            return;
        }

        if ($segment === '*') {
            foreach ($current as $key => $value) {
                $nextPath = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
                if ($segments === []) {
                    $matched[] = $nextPath;
                } elseif (is_array($value)) {
                    $this->expandSegments($value, $segments, $nextPath, $matched);
                }
            }

            return;
        }

        $key = array_key_exists($segment, $current)
            ? $segment
            : (ctype_digit($segment) && array_key_exists((int) $segment, $current) ? (int) $segment : null);

        if ($key === null) {
            return;
        }

        $nextPath = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
        if ($segments === []) {
            $matched[] = $nextPath;
        } elseif (is_array($current[$key])) {
            $this->expandSegments($current[$key], $segments, $nextPath, $matched);
        }
    }

    /**
     * @param  list<StoredFileRef>  $refs
     */
    private function sumFileBytes(array $refs): int
    {
        $total = 0;
        foreach ($refs as $ref) {
            if ($ref->sizeBytes !== null && $ref->sizeBytes > 0) {
                $total += $ref->sizeBytes;
            }
        }

        return $total;
    }

    /**
     * @return list<string>
     */
    private function computeGuestEmailHashes(SubjectIdentity $subject): array
    {
        $emails = [];
        foreach ($subject->identifiers() as $entry) {
            if ($entry['type'] === SubjectIdentifierType::Email->value) {
                $normalized = Str::lower(trim($entry['value']));
                if ($normalized !== '') {
                    $emails[] = $normalized;
                }
            }
        }

        if ($emails === []) {
            return [];
        }

        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
        $hashes = [];
        foreach (array_unique($emails) as $email) {
            $hashes[] = hash_hmac('sha256', 'type:guest_email:'.$email, $key);
        }

        return $hashes;
    }

    /**
     * @return list<string>
     */
    private function existingPurgedFields(FormSubmission $submission): array
    {
        $raw = $submission->getAttribute('privacy_purged_fields');
        if (! is_array($raw)) {
            return [];
        }

        $list = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && $entry !== '') {
                $list[] = $entry;
            }
        }

        return $list;
    }

    /**
     * @param  list<string>  $items
     * @return list<string>
     */
    private function uniqueSortedStrings(array $items): array
    {
        $unique = [];
        foreach ($items as $item) {
            $trimmed = trim($item);
            if ($trimmed !== '' && ! in_array($trimmed, $unique, true)) {
                $unique[] = $trimmed;
            }
        }

        sort($unique);

        return $unique;
    }

    private function resolveFormErasureStrategy(FormSubmission $submission, ErasureStrategy $fallback): ErasureStrategy
    {
        $form = $this->resolveFormForSubmission($submission);
        if ($form === null) {
            return $fallback;
        }

        $privacyConfig = $form->getConfig()->getPrivacyConfig();

        return $privacyConfig instanceof PrivacyConfig ? $privacyConfig->erasure : $fallback;
    }

    private function resolveFormForSubmission(FormSubmission $submission): ?AbstractForm
    {
        $formClass = $submission->form_class;
        if (! is_string($formClass) || $formClass === '' || ! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            return null;
        }

        try {
            $instance = $this->resolveContainer()->make($formClass);

            return $instance instanceof AbstractForm ? $instance : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function findSubmission(string $id, ?string $tenantId): ?FormSubmission
    {
        $query = FormSubmission::query()
            ->withoutGlobalScope('tenant')
            ->withTrashed()
            ->withTransient()
            ->whereKey($id);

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

    private function requireSubmission(Model $record): FormSubmission
    {
        if (! $record instanceof FormSubmission) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormSubmission::class.'.');
        }

        return $record;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @param  list<string>  $keys
     */
    private function firstNonEmptyString(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') {
                return trim($data[$key]);
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @param  list<string>  $keys
     */
    private function firstInt(array $data, array $keys): ?int
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_int($data[$key]) && $data[$key] >= 0) {
                return $data[$key];
            }
        }

        return null;
    }

    private function sanitizeSegment(string $value): string
    {
        $base = basename(str_replace('\\', '/', $value));
        $cleaned = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base) ?? 'record';
        $trimmed = trim($cleaned, '._-');

        return $trimmed !== '' ? $trimmed : 'record';
    }

    private function sanitizeArchivePathSegment(string $value): string
    {
        $cleaned = preg_replace('/[^A-Za-z0-9._-]+/', '_', str_replace(['\\', '/'], '_', $value)) ?? 'files';
        $trimmed = trim($cleaned, '._-');

        return $trimmed !== '' ? $trimmed : 'files';
    }

    private function logFileDeleteFailure(string $submissionId, int $errorCount): void
    {
        try {
            if ($this->resolveContainer()->bound('log')) {
                Log::warning('Skipping submission privacy mutation because stored file deletion failed.', [
                    'resource' => self::RESOURCE_NAME,
                    'submission_id' => $submissionId,
                    'file_errors' => $errorCount,
                ]);
            }
        } catch (Throwable) {
            // Logging failures must not alter the skip-on-file-error safety guarantee.
        }
    }

    private function findArchivedSchema(string $schemaHash): ?ArchivedSchema
    {
        $normalized = strtolower(trim($schemaHash));
        if ($normalized === '') {
            return null;
        }

        $archive = $this->resolveSchemaArchive();
        $cacheKey = spl_object_id($archive).'|'.spl_object_id(DB::connection()).'|'.$normalized;
        if (array_key_exists($cacheKey, $this->archivedSchemaCache)) {
            return $this->archivedSchemaCache[$cacheKey];
        }

        $found = $archive->find($normalized);
        if ($found !== null) {
            if (count($this->archivedSchemaCache) >= 128) {
                array_shift($this->archivedSchemaCache);
            }
            $this->archivedSchemaCache[$cacheKey] = $found;
        }

        return $found;
    }

    private function resolveSchemaArchive(): SchemaArchiveContract
    {
        if ($this->schemaArchive !== null) {
            return $this->schemaArchive;
        }

        $container = $this->resolveContainer();
        if ($container->bound(SchemaArchiveContract::class)) {
            return $container->make(SchemaArchiveContract::class);
        }

        if ($container->bound(SchemaArchive::class)) {
            return $container->make(SchemaArchive::class);
        }

        return new SchemaArchive($container);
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

    private function resolveDefaultAnonymiser(): Anonymiser
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return Anonymiser::null();
        }

        $mode = $container->make('config')->get('form-builder.privacy.retention.anonymiser', 'null');

        return Anonymiser::fromString(is_string($mode) ? $mode : 'null');
    }

    private function dispatch(object $event): void
    {
        $container = $this->resolveContainer();
        if ($container->bound(Dispatcher::class)) {
            $container->make(Dispatcher::class)->dispatch($event);
        }
    }

    private function resolveContainer(): Container
    {
        return IlluminateContainer::getInstance();
    }
}
