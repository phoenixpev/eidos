<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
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
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use LogicException;

final class DraftHandoffsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_draft_handoffs';

    private const DEFAULT_TABLE = 'form_draft_handoffs';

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
        return RetentionPolicy::days(7)->from(RetentionAnchor::createdAt());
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
        $anchor = $policy->getAnchor(RetentionAnchor::createdAt());
        $column = $anchor->column === RetentionAnchor::UPDATED_AT ? 'updated_at' : 'created_at';

        $query->where(static function (Builder $scope) use ($now, $column, $cutoff): void {
            $scope->where('expires_at', '<=', $now)
                ->orWhere($column, '<=', $cutoff);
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
        throw new LogicException('Draft handoffs do not support anonymisation; delete expired or erased handoffs instead.');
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
        $id = $this->stringAttribute($record, 'id');
        $normalizedTenant = TenantContext::normalize($this->stringAttribute($record, 'tenant_id'));

        $seen = [];
        $hashes = [];
        $addOwnerHash = function (?string $ownerKey) use (&$seen, &$hashes): void {
            if ($ownerKey === null || ! str_starts_with($ownerKey, 'user:')) {
                return;
            }
            $userId = trim(substr($ownerKey, 5));
            if ($userId === '') {
                return;
            }
            $hash = $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $userId);
            $key = SubjectIdentifierType::UserId->value.'|'.$hash;
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $hashes[] = ['type' => SubjectIdentifierType::UserId->value, 'hash' => $hash];
            }
        };

        $addOwnerHash($this->stringAttribute($record, 'from_owner_key'));
        $addOwnerHash($this->stringAttribute($record, 'to_owner_key'));
        $hashes = $this->mergeIndexHashes($hashes, $normalizedTenant, $id);

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $this->stringAttribute($record, 'form_key'),
            submissionId: $this->stringAttribute($record, 'subject_id'),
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
        $hashes = $this->resolveNormalizer()->hashesForIdentity($subject);
        $normalizedTenant = TenantContext::normalize($subject->tenantId());
        $ownerKey = $subject->ownerKey();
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

        if ($ownerKey !== null || $userId !== null) {
            $directQuery = DB::table($this->tableName());
            if ($normalizedTenant !== null) {
                $directQuery->where('tenant_id', $normalizedTenant);
            } else {
                $directQuery->whereNull('tenant_id');
            }

            $directQuery->where(static function ($nested) use ($ownerKey, $userId): void {
                if ($ownerKey !== null) {
                    $nested->orWhere('from_owner_key', $ownerKey)
                        ->orWhere('to_owner_key', $ownerKey);
                }

                if ($userId !== null) {
                    $nested->orWhere('subject_id', $userId);
                }
            });

            foreach ($directQuery->get(['id']) as $row) {
                $id = property_exists($row, 'id') && is_string($row->id) ? $row->id : null;
                if ($id === null || $id === '') {
                    continue;
                }

                if (! isset($matches[$id])) {
                    $matches[$id] = [
                        'role' => 'subject',
                        'fieldPaths' => [],
                        'matchedBy' => 'direct',
                    ];
                } else {
                    $matches[$id]['role'] = 'subject';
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
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $query = DB::table($this->tableName())->where('id', $ref->recordId);
        if ($ref->tenantId !== null) {
            $query->where('tenant_id', TenantContext::normalize($ref->tenantId));
        }

        $row = $query->first();
        if ($row === null) {
            return;
        }

        // Never export token_hash.
        $writer->addJson("draft_handoffs/{$ref->recordId}.json", [
            'id' => $ref->recordId,
            'draft_id' => property_exists($row, 'draft_id') ? $row->draft_id : null,
            'form_key' => property_exists($row, 'form_key') ? $row->form_key : null,
            'subject_id' => property_exists($row, 'subject_id') ? $row->subject_id : null,
            'stage' => property_exists($row, 'stage') ? $row->stage : null,
            'to_role' => property_exists($row, 'to_role') ? $row->to_role : null,
            'expires_at' => property_exists($row, 'expires_at') ? $row->expires_at : null,
            'claimed_at' => property_exists($row, 'claimed_at') ? $row->claimed_at : null,
            'created_at' => property_exists($row, 'created_at') ? $row->created_at : null,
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

        $query = DB::table($this->tableName())->where('id', $item->recordId);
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

            $deleteQuery = DB::table($this->tableName())->where('id', $item->recordId);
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
                    $configured = $container->make('config')->get('form-builder.drafts.handoff_table', 'form_draft_handoffs');
                    if (is_string($configured) && trim($configured) !== '') {
                        return trim($configured);
                    }
                }

                return 'form_draft_handoffs';
            }
        };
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

    private function tableName(): string
    {
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.drafts.handoff_table', self::DEFAULT_TABLE);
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

    private function resolveContainer(): Container
    {
        return IlluminateContainer::getInstance();
    }
}
