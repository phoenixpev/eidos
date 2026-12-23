<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormFilterPresetDefault;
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
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use LogicException;

final class FilterPresetDefaultsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const string RESOURCE_NAME = 'form_filter_preset_defaults';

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
        return RetentionPolicy::days(365)->from(RetentionAnchor::updatedAt());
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
        /** @var Builder<Model> $query */
        $query = FormFilterPresetDefault::query();

        if ($tenantId !== null) {
            $normalized = TenantContext::normalize($tenantId);
            if ($normalized !== null) {
                $query->where('tenant_id', $normalized);
            } else {
                $query->whereNull('tenant_id');
            }
        }

        $anchor = $policy->getAnchor(RetentionAnchor::updatedAt());
        $column = $anchor->column === RetentionAnchor::CREATED_AT ? 'created_at' : 'updated_at';

        $query->where($column, '<=', $cutoff);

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
        $rawId = $record->getAttribute('id');
        if (! is_int($rawId) && ! is_string($rawId)) {
            return;
        }

        $id = (string) $rawId;
        $tenantId = $this->stringAttribute($record, 'tenant_id');

        DB::transaction(function () use ($rawId, $id, $tenantId): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(self::RESOURCE_NAME, $id, $tenantId);
            DB::table(FormFilterPresetDefault::configuredTable())->where('id', $rawId)->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        throw new LogicException('Filter preset defaults do not support anonymisation; delete them instead.');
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
        $rawId = $record->getAttribute('id');
        $id = is_int($rawId) || is_string($rawId) ? (string) $rawId : null;
        $normalizedTenant = TenantContext::normalize($this->stringAttribute($record, 'tenant_id'));
        $hashes = [];

        $ownerId = $this->stringAttribute($record, 'owner_id');
        if ($ownerId !== null) {
            $hashes[] = [
                'type' => SubjectIdentifierType::UserId->value,
                'hash' => $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $ownerId),
            ];
        }

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $this->stringAttribute($record, 'form_key'),
            submissionId: null,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormFilterPresetDefault::configuredTable())) {
            /** @var LazyCollection<int, PrivacyRecordRef> $empty */
            $empty = new LazyCollection([]);

            return $empty;
        }

        $hashes = $this->resolveNormalizer()->hashesForIdentity($subject);
        $normalizedTenant = TenantContext::normalize($subject->tenantId());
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

        if ($userId !== null && $userId !== '') {
            $directQuery = DB::table(FormFilterPresetDefault::configuredTable())->where('owner_id', $userId);
            if ($normalizedTenant !== null) {
                $directQuery->where('tenant_id', $normalizedTenant);
            } else {
                $directQuery->whereNull('tenant_id');
            }

            foreach ($directQuery->get(['id']) as $row) {
                $rawId = property_exists($row, 'id') ? $row->id : null;
                if (! is_int($rawId) && ! is_string($rawId)) {
                    continue;
                }

                $id = (string) $rawId;
                $matches[$id] = [
                    'role' => 'subject',
                    'fieldPaths' => $matches[$id]['fieldPaths'] ?? [],
                    'matchedBy' => 'owner_id',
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
                $query = DB::table(FormFilterPresetDefault::configuredTable())->whereIn('id', $idChunk)->orderBy('id');
                if ($normalizedTenant !== null) {
                    $query->where('tenant_id', $normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->get(['id', 'tenant_id', 'form_key']) as $row) {
                    $rawId = property_exists($row, 'id') ? $row->id : null;
                    if (! is_int($rawId) && ! is_string($rawId)) {
                        continue;
                    }

                    $id = (string) $rawId;
                    if (! isset($matches[$id])) {
                        continue;
                    }

                    $match = $matches[$id];
                    $rowTenant = property_exists($row, 'tenant_id') && is_string($row->tenant_id) ? $row->tenant_id : null;
                    $formKey = property_exists($row, 'form_key') && is_string($row->form_key) ? $row->form_key : null;

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $rowTenant,
                        formKey: $formKey,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $query = DB::table(FormFilterPresetDefault::configuredTable())->where('id', $ref->recordId);
        if ($ref->tenantId !== null) {
            $query->where('tenant_id', TenantContext::normalize($ref->tenantId));
        }

        $row = $query->first();
        if ($row === null) {
            return;
        }

        $writer->addJson("filter_preset_defaults/{$ref->recordId}.json", [
            'id' => $ref->recordId,
            'form_key' => property_exists($row, 'form_key') ? $row->form_key : null,
            'preset_ref' => property_exists($row, 'preset_ref') ? $row->preset_ref : null,
            'created_at' => property_exists($row, 'created_at') ? $row->created_at : null,
            'updated_at' => property_exists($row, 'updated_at') ? $row->updated_at : null,
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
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

        $query = DB::table(FormFilterPresetDefault::configuredTable())->where('id', $item->recordId);
        if ($item->tenantId !== null) {
            $query->where('tenant_id', TenantContext::normalize($item->tenantId));
        }

        if ($query->first(['id']) === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        DB::transaction(function () use ($item): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $item->recordId,
                $item->tenantId,
            );

            $deleteQuery = DB::table(FormFilterPresetDefault::configuredTable())->where('id', $item->recordId);
            if ($item->tenantId !== null) {
                $deleteQuery->where('tenant_id', TenantContext::normalize($item->tenantId));
            }
            $deleteQuery->delete();
        });

        return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
    }

    private function stringAttribute(Model $record, string $key): ?string
    {
        $value = $record->getAttribute($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function resolveNormalizer(): SubjectNormalizer
    {
        if ($this->normalizer !== null) {
            return $this->normalizer;
        }

        $container = IlluminateContainer::getInstance();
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

        $container = IlluminateContainer::getInstance();
        if ($container->bound(PrivacyManager::class)) {
            return $container->make(PrivacyManager::class);
        }

        return new PrivacyManager($container);
    }
}
