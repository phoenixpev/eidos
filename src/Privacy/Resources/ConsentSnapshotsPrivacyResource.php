<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormSubmission;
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

final class ConsentSnapshotsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_consent_snapshots';

    private const DEFAULT_TABLE = 'form_consent_snapshots';

    private const ANONYMISED_OWNER_MARKER = 'anonymised';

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

    public function defaultPolicy(): ?RetentionPolicy
    {
        return null;
    }

    public function supportsAnonymise(): bool
    {
        return true;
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

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where('owner_key', '!=', self::ANONYMISED_OWNER_MARKER);
        }

        $anchor = $policy->getAnchor(RetentionAnchor::submittedAt());
        $column = $anchor->column === RetentionAnchor::CREATED_AT ? 'created_at' : 'submitted_at_utc';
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
        $id = $this->stringAttribute($record, 'id');
        if ($id === null) {
            return;
        }

        $tenantId = $this->stringAttribute($record, 'tenant_id');
        $rawConsents = $record->getAttribute('consents');
        $anonymisedConsents = $this->anonymiseConsentsPayload($rawConsents);

        DB::transaction(function () use ($id, $tenantId, $anonymisedConsents): void {
            // Preserve form_key, form_version, submitted_at_utc, and wording hashes; drop subject links, IP hash, and UA.
            // Note: form_consent_snapshots has no updated_at column.
            DB::table($this->tableName())
                ->where('id', $id)
                ->update([
                    'subject_type' => null,
                    'subject_id' => null,
                    'owner_key' => self::ANONYMISED_OWNER_MARKER,
                    'idempotency_key' => null,
                    'ip_hash' => '',
                    'user_agent' => null,
                    'consents' => json_encode($anonymisedConsents, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                ]);

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(self::RESOURCE_NAME, $id, $tenantId);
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
        $id = $this->stringAttribute($record, 'id');
        $normalizedTenant = TenantContext::normalize($this->stringAttribute($record, 'tenant_id'));
        $subjectType = $this->stringAttribute($record, 'subject_type');
        $subjectId = $this->stringAttribute($record, 'subject_id');

        $seen = [];
        $hashes = [];
        $addUserHash = function (string $userId) use (&$seen, &$hashes): void {
            $trimmed = trim($userId);
            if ($trimmed === '') {
                return;
            }
            $hash = $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $trimmed);
            $key = SubjectIdentifierType::UserId->value.'|'.$hash;
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $hashes[] = ['type' => SubjectIdentifierType::UserId->value, 'hash' => $hash];
            }
        };

        $ownerKey = $this->stringAttribute($record, 'owner_key');
        if ($ownerKey !== null && $ownerKey !== self::ANONYMISED_OWNER_MARKER && str_starts_with($ownerKey, 'user:')) {
            $addUserHash(substr($ownerKey, 5));
        }

        if ($subjectType !== null && $subjectType !== FormSubmission::class && $subjectId !== null) {
            $addUserHash($subjectId);
        }

        $hashes = $this->mergeIndexHashes($hashes, $normalizedTenant, $id);

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $this->stringAttribute($record, 'form_key'),
            submissionId: $subjectType === FormSubmission::class ? $subjectId : null,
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

        if ($ownerKey !== null || ($userType !== null && $userId !== null)) {
            $directQuery = DB::table($this->tableName());
            if ($normalizedTenant !== null) {
                $directQuery->where('tenant_id', $normalizedTenant);
            } else {
                $directQuery->whereNull('tenant_id');
            }

            $directQuery->where(static function ($nested) use ($ownerKey, $userType, $userId): void {
                if ($ownerKey !== null) {
                    $nested->orWhere('owner_key', $ownerKey);
                }

                if ($userType !== null && $userId !== null) {
                    $nested->orWhere(static function ($subj) use ($userType, $userId): void {
                        $subj->where('subject_type', $userType)
                            ->where('subject_id', $userId);
                    });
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

                foreach ($query->get(['id', 'tenant_id', 'form_key', 'subject_type', 'subject_id']) as $row) {
                    $id = property_exists($row, 'id') && is_string($row->id) ? $row->id : null;
                    if ($id === null || ! isset($matches[$id])) {
                        continue;
                    }

                    $match = $matches[$id];
                    $rowTenant = property_exists($row, 'tenant_id') && is_string($row->tenant_id) ? $row->tenant_id : null;
                    $formKey = property_exists($row, 'form_key') && is_string($row->form_key) ? $row->form_key : null;
                    $subjectType = property_exists($row, 'subject_type') && is_string($row->subject_type) ? $row->subject_type : null;
                    $subjectId = property_exists($row, 'subject_id') && is_string($row->subject_id) ? $row->subject_id : null;

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $rowTenant,
                        formKey: $formKey,
                        submissionId: $subjectType === FormSubmission::class ? $subjectId : null,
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

        $consents = property_exists($row, 'consents') && is_string($row->consents)
            ? json_decode($row->consents, true)
            : [];

        $writer->addJson("consent/{$ref->recordId}.json", [
            'id' => $ref->recordId,
            'form_key' => property_exists($row, 'form_key') ? $row->form_key : null,
            'form_version' => property_exists($row, 'form_version') ? $row->form_version : null,
            'consents' => is_array($consents) ? $consents : [],
            'submitted_at_utc' => property_exists($row, 'submitted_at_utc') ? $row->submitted_at_utc : null,
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        $action = $this->configuredErasureAction();

        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: $action,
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

        $row = $query->first();
        if ($row === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        if ($item->action === 'delete') {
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

        $anonymisedConsents = $this->anonymiseConsentsPayload(property_exists($row, 'consents') ? $row->consents : null);

        DB::transaction(function () use ($item, $anonymisedConsents): void {
            DB::table($this->tableName())
                ->where('id', $item->recordId)
                ->update([
                    'subject_type' => null,
                    'subject_id' => null,
                    'owner_key' => self::ANONYMISED_OWNER_MARKER,
                    'idempotency_key' => null,
                    'ip_hash' => '',
                    'user_agent' => null,
                    'consents' => json_encode($anonymisedConsents, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                ]);

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $item->recordId,
                $item->tenantId,
            );
        });

        return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'anonymised');
    }

    /**
     * @return list<array{field: string|null, accepted: bool|null, wording_hash: string}>
     */
    private function anonymiseConsentsPayload(mixed $raw): array
    {
        $decoded = is_array($raw)
            ? $raw
            : (is_string($raw) && $raw !== '' ? json_decode($raw, true) : []);

        if (! is_array($decoded)) {
            return [];
        }

        $entries = [];
        foreach ($decoded as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $existingHash = isset($entry['wording_hash']) && is_string($entry['wording_hash'])
                ? $entry['wording_hash']
                : null;
            $wording = isset($entry['wording']) && is_string($entry['wording']) ? $entry['wording'] : '';

            $entries[] = [
                'field' => isset($entry['field']) && is_string($entry['field']) ? $entry['field'] : null,
                'accepted' => isset($entry['accepted']) && is_bool($entry['accepted']) ? $entry['accepted'] : null,
                'wording_hash' => $existingHash ?? hash('sha256', $wording),
            ];
        }

        return $entries;
    }

    /**
     * @return 'anonymise'|'delete'
     */
    private function configuredErasureAction(): string
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return 'anonymise';
        }

        $mode = $container->make('config')->get('form-builder.privacy.dsr.consent_snapshots_on_erasure', 'anonymise');

        return is_string($mode) && strtolower(trim($mode)) === 'delete' ? 'delete' : 'anonymise';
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

            public $timestamps = false;

            protected $keyType = 'string';

            /** @var list<string> */
            protected $guarded = [];

            public function getTable(): string
            {
                $container = IlluminateContainer::getInstance();
                if ($container->bound('config')) {
                    $configured = $container->make('config')->get('form-builder.compliance.consent_table', 'form_consent_snapshots');
                    if (is_string($configured) && trim($configured) !== '') {
                        return trim($configured);
                    }
                }

                return 'form_consent_snapshots';
            }
        };
    }

    private function tableName(): string
    {
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.compliance.consent_table', self::DEFAULT_TABLE);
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
