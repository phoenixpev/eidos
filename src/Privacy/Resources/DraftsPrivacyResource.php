<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Drivers\Draft\DatabaseDraftDriver;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\NullDraftDriver;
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
use Eidos\Forms\Privacy\Retention\LegalHoldService;
use Eidos\Forms\Privacy\Retention\LegalHoldSubjectRef;
use Eidos\Forms\Privacy\Retention\RetentionAnchor;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Retention\StoredFileRef;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Resume\Models\FormGuestResume;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use LogicException;

final class DraftsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_drafts';

    private const DEFAULT_TABLE = 'form_drafts';

    private const OWNER_REF_PREFIX = 'owner:';

    public function __construct(
        private readonly ?DraftDriverContract $driver = null,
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
        $ttlDays = 30;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.drafts.ttl_days', 30);
            if (is_int($raw) && $raw >= 0) {
                $ttlDays = $raw;
            } elseif (is_numeric($raw) && (int) $raw >= 0) {
                $ttlDays = (int) $raw;
            }
        }

        return RetentionPolicy::days($ttlDays)->from(RetentionAnchor::updatedAt());
    }

    public function supportsAnonymise(): bool
    {
        return false;
    }

    /**
     * @return Builder<Model>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        $query = $this->newModel()->newQuery();

        if ($tenantId !== null) {
            $normalized = TenantContext::normalize($tenantId);
            if ($normalized !== null) {
                $query->where('tenant_id', $normalized);
            } else {
                $query->whereNull('tenant_id');
            }
        }

        $now = CarbonImmutable::now('UTC');
        $anchor = $policy->getAnchor(RetentionAnchor::updatedAt());
        $anchorColumn = $anchor->column === RetentionAnchor::CREATED_AT ? 'created_at' : 'updated_at';

        $query->where(static function (Builder $scope) use ($now, $anchorColumn, $cutoff): void {
            $scope->where(static function (Builder $expired) use ($now): void {
                $expired->whereNotNull('expires_at')
                    ->where('expires_at', '<=', $now);
            })->orWhere(static function (Builder $stale) use ($anchorColumn, $cutoff): void {
                $stale->whereNull('expires_at')
                    ->where($anchorColumn, '<=', $cutoff);
            });
        });

        return $query;
    }

    /**
     * @return iterable<StoredFileRef>
     */
    public function files(Model $record): iterable
    {
        return [];
    }

    public function delete(Model $record): void
    {
        $id = $this->stringAttribute($record, 'id');
        if ($id === null) {
            return;
        }

        $tenantId = $this->stringAttribute($record, 'tenant_id');

        DB::transaction(function () use ($id, $tenantId): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(self::RESOURCE_NAME, $id, $tenantId);
            DB::table($this->tableName())->where('id', $id)->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        throw new LogicException('Drafts do not support anonymisation; delete expired or erased drafts instead.');
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void
    {
        $id = $this->stringAttribute($record, 'id');
        if ($id === null || $paths === []) {
            return;
        }

        $tenantId = $this->stringAttribute($record, 'tenant_id');
        $payload = $this->decodePayload($record->getAttribute('payload'));
        $payload = $this->purgePayloadPaths($payload, $paths, $anonymiser);

        DB::transaction(function () use ($id, $tenantId, $payload, $paths): void {
            DB::table($this->tableName())
                ->where('id', $id)
                ->update([
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
                ]);

            $this->resolvePrivacyManager()->indexer()->deleteForFields(self::RESOURCE_NAME, $id, $paths, $tenantId);
        });
    }

    public function legalHoldKey(Model $record): LegalHoldSubjectRef
    {
        $id = $this->stringAttribute($record, 'id');
        $tenantId = $this->stringAttribute($record, 'tenant_id');
        $normalizedTenant = TenantContext::normalize($tenantId);
        $subjectHashes = $this->hashesForOwnerKey($this->stringAttribute($record, 'owner_key'));

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $this->stringAttribute($record, 'form_key'),
            submissionId: $this->stringAttribute($record, 'subject_id'),
            subjectHashes: $subjectHashes,
            resource: self::RESOURCE_NAME,
            recordId: $id,
        );
    }

    public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
    {
        $driver = $this->resolveDriver();
        if ($driver === null || $driver instanceof NullDraftDriver) {
            return 0;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $ownerHashes = $this->hashesForOwnerKey($ownerKey);

        if ($driver instanceof DatabaseDraftDriver) {
            return $this->deleteDatabaseRowsForOwner($ownerKey, $normalizedTenant, $ownerHashes);
        }

        if ($this->hasBlockingHoldForNonDbOwner($ownerKey, $normalizedTenant, $ownerHashes)) {
            return 0;
        }

        return $driver->deleteForOwner($ownerKey, $normalizedTenant);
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
            $ownerQuery = DB::table($this->tableName())->where('owner_key', $ownerKey);
            if ($normalizedTenant !== null) {
                $ownerQuery->where('tenant_id', $normalizedTenant);
            } else {
                $ownerQuery->whereNull('tenant_id');
            }

            foreach ($ownerQuery->get(['id']) as $row) {
                $id = property_exists($row, 'id') && is_string($row->id) ? $row->id : null;
                if ($id === null || $id === '') {
                    continue;
                }

                if (! isset($matches[$id])) {
                    $matches[$id] = [
                        'role' => 'subject',
                        'fieldPaths' => [],
                        'matchedBy' => 'owner_key',
                    ];
                } else {
                    $matches[$id]['role'] = 'subject';
                }
            }
        }

        $guestEmailHashes = [];
        foreach ($subject->identifiers() as $entry) {
            if ($entry['type'] === SubjectIdentifierType::Email->value) {
                $guestEmailHashes[] = GuestResumeService::hashEmail($entry['value']);
            }
        }
        $guestEmailHashes = array_values(array_unique($guestEmailHashes));

        if ($guestEmailHashes !== [] && Schema::hasTable(FormGuestResume::configuredTable())) {
            foreach (array_chunk($guestEmailHashes, 500) as $hashChunk) {
                $resumeQuery = DB::table(FormGuestResume::configuredTable())
                    ->whereIn('email_hash', $hashChunk);
                if ($normalizedTenant !== null) {
                    $resumeQuery->where('tenant_id', $normalizedTenant);
                } else {
                    $resumeQuery->whereNull('tenant_id');
                }

                foreach ($resumeQuery->pluck('draft_id') as $draftId) {
                    if (! is_string($draftId) || $draftId === '') {
                        continue;
                    }

                    if (! isset($matches[$draftId])) {
                        $matches[$draftId] = [
                            'role' => 'subject',
                            'fieldPaths' => [],
                            'matchedBy' => 'guest_resume',
                        ];
                    } else {
                        $matches[$draftId]['role'] = 'subject';
                    }
                }
            }
        }

        $includeDriverOwnerRef = $ownerKey !== null && $this->usesNonDatabaseDriver();

        return LazyCollection::make(function () use ($matches, $normalizedTenant, $ownerKey, $includeDriverOwnerRef) {
            if ($matches !== []) {
                $ids = array_keys($matches);
                sort($ids);

                foreach (array_chunk($ids, 500) as $idChunk) {
                    $query = DB::table($this->tableName())->whereIn('id', $idChunk)->orderBy('id');
                    if ($normalizedTenant !== null) {
                        $query->where('tenant_id', $normalizedTenant);
                    } else {
                        $query->whereNull('tenant_id');
                    }

                    foreach ($query->get(['id', 'tenant_id', 'form_key', 'subject_id']) as $row) {
                        $id = property_exists($row, 'id') && is_string($row->id) ? $row->id : null;
                        if ($id === null || ! isset($matches[$id])) {
                            continue;
                        }

                        $match = $matches[$id];
                        $rowTenant = property_exists($row, 'tenant_id') && is_string($row->tenant_id) ? $row->tenant_id : null;
                        $formKey = property_exists($row, 'form_key') && is_string($row->form_key) ? $row->form_key : null;
                        $subjectId = property_exists($row, 'subject_id') && is_string($row->subject_id) ? $row->subject_id : null;

                        yield new PrivacyRecordRef(
                            resource: self::RESOURCE_NAME,
                            recordId: $id,
                            role: $match['role'],
                            matchedFieldPaths: $match['fieldPaths'],
                            tenantId: $rowTenant,
                            formKey: $formKey,
                            submissionId: $subjectId,
                            matchedBy: $match['matchedBy'],
                        );
                    }
                }
            }

            if ($includeDriverOwnerRef) {
                yield new PrivacyRecordRef(
                    resource: self::RESOURCE_NAME,
                    recordId: self::OWNER_REF_PREFIX.$ownerKey,
                    role: 'subject',
                    tenantId: $normalizedTenant,
                    matchedBy: 'owner_driver',
                );
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        if (str_starts_with($ref->recordId, self::OWNER_REF_PREFIX)) {
            return;
        }

        $query = DB::table($this->tableName())->where('id', $ref->recordId);
        if ($ref->tenantId !== null) {
            $query->where('tenant_id', TenantContext::normalize($ref->tenantId));
        }

        $row = $query->first();
        if ($row === null) {
            return;
        }

        $writer->addJson("drafts/{$ref->recordId}.json", [
            'id' => $ref->recordId,
            'form_key' => property_exists($row, 'form_key') ? $row->form_key : null,
            'subject_id' => property_exists($row, 'subject_id') ? $row->subject_id : null,
            'label' => property_exists($row, 'label') ? $row->label : null,
            'version' => property_exists($row, 'version') ? $row->version : null,
            'schema_hash' => property_exists($row, 'schema_hash') ? $row->schema_hash : null,
            'last_active_step' => property_exists($row, 'last_active_step') ? $row->last_active_step : null,
            'payload' => $this->decodePayload(property_exists($row, 'payload') ? $row->payload : null),
            'expires_at' => property_exists($row, 'expires_at') ? $row->expires_at : null,
            'created_at' => property_exists($row, 'created_at') ? $row->created_at : null,
            'updated_at' => property_exists($row, 'updated_at') ? $row->updated_at : null,
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        if ($ref->role === 'mention' && ! str_starts_with($ref->recordId, self::OWNER_REF_PREFIX)) {
            return new ErasurePlanItem(
                resource: self::RESOURCE_NAME,
                recordId: $ref->recordId,
                role: 'mention',
                action: 'purge_fields',
                fieldPaths: $ref->matchedFieldPaths,
                tenantId: $ref->tenantId,
                formKey: $ref->formKey,
                matchedBy: $ref->matchedBy,
            );
        }

        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: 'subject',
            action: 'delete',
            fieldPaths: $ref->matchedFieldPaths,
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

        if (str_starts_with($item->recordId, self::OWNER_REF_PREFIX)) {
            $ownerKey = substr($item->recordId, strlen(self::OWNER_REF_PREFIX));
            $normalizedTenant = TenantContext::normalize($item->tenantId);
            if ($this->usesNonDatabaseDriver() && $this->hasBlockingHoldForNonDbOwner($ownerKey, $normalizedTenant, $this->hashesForOwnerKey($ownerKey))) {
                return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
            }

            $this->deleteForOwner($ownerKey, $normalizedTenant);

            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        $query = DB::table($this->tableName())->where('id', $item->recordId);
        if ($item->tenantId !== null) {
            $query->where('tenant_id', TenantContext::normalize($item->tenantId));
        }

        $row = $query->first();
        if ($row === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        if ($item->action === 'purge_fields') {
            $payload = $this->purgePayloadPaths(
                $this->decodePayload(property_exists($row, 'payload') ? $row->payload : null),
                $item->fieldPaths,
                Anonymiser::null(),
            );

            DB::transaction(function () use ($item, $payload): void {
                DB::table($this->tableName())
                    ->where('id', $item->recordId)
                    ->update([
                        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                        'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
                    ]);

                $this->resolvePrivacyManager()->indexer()->deleteForFields(
                    self::RESOURCE_NAME,
                    $item->recordId,
                    $item->fieldPaths,
                    $item->tenantId,
                );
            });

            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'fields_purged');
        }

        DB::transaction(function () use ($item): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $item->recordId,
                $item->tenantId,
            );

            $deleteQuery = DB::table($this->tableName())->where('id', $item->recordId);
            if ($item->tenantId !== null) {
                $deleteQuery->where('tenant_id', TenantContext::normalize($item->tenantId));
            }
            $deleteQuery->delete();
        });

        return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $paths
     * @return array<string, mixed>
     */
    private function purgePayloadPaths(array $payload, array $paths, Anonymiser $anonymiser): array
    {
        foreach ($paths as $path) {
            if (str_contains($path, '*')) {
                $payload = PathResolver::forgetAtPaths($payload, [$path]);

                continue;
            }

            if (PathResolver::exists($payload, $path)) {
                $replacement = $anonymiser->apply(PathResolver::get($payload, $path), null);
                if ($replacement === null) {
                    PathResolver::forget($payload, $path);
                } else {
                    PathResolver::set($payload, $path, $replacement);
                }
            }
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(mixed $raw): array
    {
        if (is_array($raw)) {
            /** @var array<string, mixed> $raw */
            return $raw;
        }

        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function stringAttribute(Model $record, string $key): ?string
    {
        $value = $record->getAttribute($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function usesNonDatabaseDriver(): bool
    {
        if ($this->driver !== null) {
            return ! ($this->driver instanceof DatabaseDraftDriver)
                && ! ($this->driver instanceof NullDraftDriver);
        }

        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return false;
        }

        $driverName = $container->make('config')->get('form-builder.drafts.driver', 'database');

        return is_string($driverName) && ! in_array(strtolower(trim($driverName)), ['database', 'null'], true);
    }

    private function resolveDriver(): ?DraftDriverContract
    {
        if ($this->driver !== null) {
            return $this->driver;
        }

        $container = $this->resolveContainer();
        if (! $container->bound(DraftManager::class)) {
            return null;
        }

        $manager = $container->make(DraftManager::class);
        $driver = $manager->driver();

        return $driver instanceof DraftDriverContract ? $driver : null;
    }

    /**
     * @return list<array{type: string, hash: string}>
     */
    private function hashesForOwnerKey(?string $ownerKey): array
    {
        if ($ownerKey === null || ! str_starts_with($ownerKey, 'user:')) {
            return [];
        }

        $userId = trim(substr($ownerKey, 5));
        if ($userId === '') {
            return [];
        }

        return [[
            'type' => SubjectIdentifierType::UserId->value,
            'hash' => $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $userId),
        ]];
    }

    /**
     * @param  list<array{type: string, hash: string}>  $ownerHashes
     */
    private function deleteDatabaseRowsForOwner(string $ownerKey, ?string $normalizedTenant, array $ownerHashes): int
    {
        $legalHolds = $this->resolveLegalHoldService();
        $query = DB::table($this->tableName())->where('owner_key', $ownerKey);
        if ($normalizedTenant !== null) {
            $query->where('tenant_id', $normalizedTenant);
        } else {
            $query->whereNull('tenant_id');
        }

        $rows = $query->get(['id', 'tenant_id', 'form_key', 'subject_id']);
        /** @var array<int, string> $rowIds */
        $rowIds = [];
        /** @var list<array{idx: int, id: string, tenantId: string|null, formKey: string|null, subjectId: string|null}> $candidates */
        $candidates = [];

        foreach ($rows as $idx => $row) {
            $id = property_exists($row, 'id') && is_string($row->id) && $row->id !== '' ? $row->id : null;
            if ($id === null) {
                continue;
            }

            $rowTenant = property_exists($row, 'tenant_id') && is_string($row->tenant_id) && $row->tenant_id !== '' ? $row->tenant_id : null;
            $formKey = property_exists($row, 'form_key') && is_string($row->form_key) && $row->form_key !== '' ? $row->form_key : null;
            $subjectId = property_exists($row, 'subject_id') && is_string($row->subject_id) && $row->subject_id !== '' ? $row->subject_id : null;

            $rowIds[$idx] = $id;
            $candidates[] = [
                'idx' => $idx,
                'id' => $id,
                'tenantId' => TenantContext::normalize($rowTenant),
                'formKey' => $formKey,
                'subjectId' => $subjectId,
            ];
        }

        /** @var array<string, list<array{type: string, hash: string}>> $indexedHashesByRecord */
        $indexedHashesByRecord = [];
        if ($rowIds !== []) {
            foreach (array_chunk(array_values($rowIds), 500) as $idChunk) {
                $indexRows = FormSubjectIndex::query()
                    ->where('resource', self::RESOURCE_NAME)
                    ->whereIn('record_id', $idChunk)
                    ->when(
                        $normalizedTenant !== null,
                        static fn ($q) => $q->where('tenant_id', $normalizedTenant),
                        static fn ($q) => $q->whereNull('tenant_id'),
                    )
                    ->get(['record_id', 'identifier_type', 'identifier_hash']);

                foreach ($indexRows as $indexRow) {
                    $indexedHashesByRecord[$indexRow->record_id][] = [
                        'type' => $indexRow->identifier_type,
                        'hash' => $indexRow->identifier_hash,
                    ];
                }
            }
        }

        /** @var array<int, LegalHoldSubjectRef> $holdRefs */
        $holdRefs = [];
        foreach ($candidates as $candidate) {
            /** @var array<string, array{type: string, hash: string}> $mergedHashes */
            $mergedHashes = [];
            foreach ($ownerHashes as $entry) {
                $mergedHashes[$entry['type'].'|'.$entry['hash']] = $entry;
            }
            foreach ($indexedHashesByRecord[$candidate['id']] ?? [] as $entry) {
                $mergedHashes[$entry['type'].'|'.$entry['hash']] = $entry;
            }

            $holdRefs[$candidate['idx']] = new LegalHoldSubjectRef(
                tenantId: $candidate['tenantId'],
                formKey: $candidate['formKey'],
                submissionId: $candidate['subjectId'],
                subjectHashes: array_values($mergedHashes),
                resource: self::RESOURCE_NAME,
                recordId: $candidate['id'],
            );
        }

        /** @var list<string> $deletableIds */
        $deletableIds = [];
        if ($holdRefs !== []) {
            $holdsByIdx = $legalHolds->matchingHoldsForChunk($holdRefs, $normalizedTenant);
            foreach ($rowIds as $idx => $id) {
                if (isset($holdsByIdx[$idx]) && $holdsByIdx[$idx]->isNotEmpty()) {
                    continue;
                }

                $deletableIds[] = $id;
            }
        }

        if ($deletableIds === []) {
            return 0;
        }

        $indexer = $this->resolvePrivacyManager()->indexer();

        return DB::transaction(function () use ($deletableIds, $normalizedTenant, $indexer): int {
            $deleted = 0;
            foreach (array_chunk($deletableIds, 500) as $idChunk) {
                foreach ($idChunk as $id) {
                    $indexer->deleteForRecord(self::RESOURCE_NAME, $id, $normalizedTenant);
                }

                $deleteQuery = DB::table($this->tableName())->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $deleteQuery->where('tenant_id', $normalizedTenant);
                } else {
                    $deleteQuery->whereNull('tenant_id');
                }
                $deleted += $deleteQuery->delete();
            }

            return $deleted;
        });
    }

    /**
     * @param  list<array{type: string, hash: string}>  $ownerHashes
     */
    private function hasBlockingHoldForNonDbOwner(string $ownerKey, ?string $normalizedTenant, array $ownerHashes): bool
    {
        $holdQuery = FormLegalHold::query()->active();
        if ($normalizedTenant !== null) {
            $holdQuery->where(static function (Builder $q) use ($normalizedTenant): void {
                $q->where('tenant_id', $normalizedTenant)
                    ->orWhere(static function (Builder $tenantHold) use ($normalizedTenant): void {
                        $tenantHold->where('scope_type', LegalHoldScope::TYPE_TENANT)
                            ->where('scope_ref', $normalizedTenant);
                    });
            });
        } else {
            $holdQuery->whereNull('tenant_id');
        }

        /** @var Collection<int, FormLegalHold> $activeHolds */
        $activeHolds = $holdQuery->get(['scope_type', 'scope_ref', 'subject_hashes']);
        if ($activeHolds->isEmpty()) {
            return false;
        }

        $hashLookup = [];
        foreach ($ownerHashes as $entry) {
            $hashLookup[$entry['type'].'|'.$entry['hash']] = true;
        }

        /** @var list<string> $dbIds */
        $dbIds = DB::table($this->tableName())
            ->where('owner_key', $ownerKey)
            ->when(
                $normalizedTenant !== null,
                static fn ($q) => $q->where('tenant_id', $normalizedTenant),
                static fn ($q) => $q->whereNull('tenant_id'),
            )
            ->pluck('id')
            ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
            ->values()
            ->all();

        foreach (array_chunk($dbIds, 500) as $idChunk) {
            $indexRows = FormSubjectIndex::query()
                ->where('resource', self::RESOURCE_NAME)
                ->whereIn('record_id', $idChunk)
                ->when(
                    $normalizedTenant !== null,
                    static fn ($q) => $q->where('tenant_id', $normalizedTenant),
                    static fn ($q) => $q->whereNull('tenant_id'),
                )
                ->get(['identifier_type', 'identifier_hash']);

            foreach ($indexRows as $indexRow) {
                $hashLookup[$indexRow->identifier_type.'|'.$indexRow->identifier_hash] = true;
            }
        }

        foreach ($activeHolds as $hold) {
            if ($hold->scope_type === LegalHoldScope::TYPE_TENANT) {
                if ($normalizedTenant !== null && $hold->scope_ref === $normalizedTenant) {
                    return true;
                }

                continue;
            }

            if (in_array($hold->scope_type, [LegalHoldScope::TYPE_FORM, LegalHoldScope::TYPE_SUBMISSION], true)) {
                return true;
            }

            if ($hold->scope_type === LegalHoldScope::TYPE_SUBJECT) {
                foreach ($hold->subject_hashes ?? [] as $entry) {
                    if (isset($hashLookup[$entry['type'].'|'.$entry['hash']])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function newModel(): Model
    {
        return new class extends Model
        {
            public $incrementing = false;

            protected $keyType = 'string';

            /** @var list<string> */
            protected $guarded = [];

            public function getTable(): string
            {
                $container = IlluminateContainer::getInstance();
                if ($container->bound('config')) {
                    $configured = $container->make('config')->get('form-builder.drafts.table', 'form_drafts');
                    if (is_string($configured) && trim($configured) !== '') {
                        return trim($configured);
                    }
                }

                return 'form_drafts';
            }
        };
    }

    private function tableName(): string
    {
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.drafts.table', self::DEFAULT_TABLE);
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return self::DEFAULT_TABLE;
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

    private function resolveLegalHoldService(): LegalHoldService
    {
        $container = $this->resolveContainer();
        if ($container->bound(LegalHoldService::class)) {
            return $container->make(LegalHoldService::class);
        }

        return new LegalHoldService($this->resolveNormalizer(), $container);
    }

    private function resolveContainer(): Container
    {
        return IlluminateContainer::getInstance();
    }
}
