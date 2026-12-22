<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Destinations\Models\FormIdempotencyRecord;
use Eidos\Forms\Models\FormSubmission;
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
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

final class IdempotencyRecordsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_idempotency_records';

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

    public function defaultPolicy(): RetentionPolicy
    {
        $hours = 192;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.integrations.offline.idempotency_retention_hours', 192);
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
        return true;
    }

    /**
     * @return Builder<FormIdempotencyRecord>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormIdempotencyRecord> $query */
        $query = FormIdempotencyRecord::query();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where(static function (Builder $scope): void {
                $scope->whereNotNull('response_body')
                    ->orWhere('owner_key', '!=', self::ANONYMISED_OWNER_MARKER);
            });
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
        $idempotency = $this->requireRecord($record);

        DB::transaction(function () use ($idempotency): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $idempotency->id,
                $idempotency->tenant_id,
            );
            $idempotency->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $idempotency = $this->requireRecord($record);

        DB::transaction(function () use ($idempotency): void {
            // Wipe encrypted response_body and owner identifiers while preserving the key guard against replay.
            $idempotency->response_body = null;
            $idempotency->owner_key = self::ANONYMISED_OWNER_MARKER;
            $idempotency->client_item_id = null;
            $idempotency->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $idempotency->id,
                $idempotency->tenant_id,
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
        $idempotency = $this->requireRecord($record);
        $hashes = [];

        if ($idempotency->owner_key !== self::ANONYMISED_OWNER_MARKER && str_starts_with($idempotency->owner_key, 'user:')) {
            $userId = trim(substr($idempotency->owner_key, 5));
            if ($userId !== '') {
                $hashes[] = [
                    'type' => SubjectIdentifierType::UserId->value,
                    'hash' => $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $userId),
                ];
            }
        }

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($idempotency->tenant_id),
            formKey: $idempotency->form_key,
            submissionId: $idempotency->submission_id,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $idempotency->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormIdempotencyRecord::configuredTable())) {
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

        $ownerKey = $subject->ownerKey();
        if ($ownerKey !== null) {
            $query = FormIdempotencyRecord::query()
                ->forTenant($normalizedTenant)
                ->where('owner_key', $ownerKey);

            foreach ($query->get(['id']) as $row) {
                if (! isset($matches[$row->id])) {
                    $matches[$row->id] = [
                        'role' => 'subject',
                        'fieldPaths' => ['response_body', 'owner_key'],
                        'matchedBy' => 'owner_key',
                    ];
                } else {
                    $matches[$row->id]['role'] = 'subject';
                }
            }
        }

        $submissionIds = $this->locateSubmissionIds($subject, $index, $hashes, $normalizedTenant);
        if ($submissionIds !== []) {
            foreach (array_chunk($submissionIds, 500) as $submissionChunk) {
                $query = FormIdempotencyRecord::query()
                    ->forTenant($normalizedTenant)
                    ->whereIn('submission_id', $submissionChunk);

                foreach ($query->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['response_body', 'owner_key'],
                            'matchedBy' => 'submission_id',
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
                $query = FormIdempotencyRecord::query()
                    ->forTenant($normalizedTenant)
                    ->whereIn('id', $idChunk);

                foreach ($query->lazyById(200) as $record) {
                    $match = $matches[$record->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $record->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'] !== [] ? $match['fieldPaths'] : ['response_body'],
                        tenantId: $record->tenant_id,
                        formKey: $record->form_key,
                        submissionId: $record->submission_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $record = $this->findRecord($ref->recordId, $ref->tenantId);
        if ($record === null) {
            return;
        }

        // Exclude scope_hash, idempotency_key, token_id, fingerprint, and response_body.
        $writer->addJson("idempotency_records/{$record->id}.json", [
            'id' => $record->id,
            'form_key' => $record->form_key,
            'submission_id' => $record->submission_id,
            'status' => $record->status,
            'response_status' => $record->response_status,
            'source' => $record->source,
            'client_captured_at' => $record->client_captured_at?->toIso8601String(),
            'expires_at' => $record->expires_at->toIso8601String(),
            'created_at' => $record->created_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'anonymise',
            fieldPaths: ['response_body', 'owner_key'],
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

        $record = $this->findRecord($item->recordId, $item->tenantId);
        if ($record === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, $item->action === 'delete' ? 'deleted' : 'anonymised');
        }

        if ($item->action === 'delete') {
            $this->delete($record);

            return new ErasureOutcome(self::RESOURCE_NAME, $record->id, 'deleted');
        }

        $this->anonymise($record, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $record->id, 'anonymised');
    }

    /**
     * @param  list<array{type: string, hash: string}>  $hashes
     * @return list<string>
     */
    private function locateSubmissionIds(
        SubjectIdentity $subject,
        SubjectIndex $index,
        array $hashes,
        ?string $normalizedTenant,
    ): array {
        $seen = [];

        foreach ($index->groupedByRecord(SubmissionsPrivacyResource::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            if ($entry['role'] === 'subject' && $entry['recordId'] !== '') {
                $seen[$entry['recordId']] = true;
            }
        }

        $table = (new FormSubmission)->getTable();
        if (! Schema::hasTable($table)) {
            $ids = array_keys($seen);
            sort($ids);

            return $ids;
        }

        $userType = $subject->userType();
        $userId = $subject->userId();
        $guestEmailHashes = [];
        foreach ($subject->identifiers() as $entry) {
            if ($entry['type'] === SubjectIdentifierType::Email->value) {
                $guestEmailHashes[] = GuestResumeService::hashEmail($entry['value']);
            }
        }
        $guestEmailHashes = array_values(array_unique($guestEmailHashes));

        if (($userType !== null && $userId !== null) || $guestEmailHashes !== []) {
            $query = DB::table($table);
            if ($normalizedTenant !== null) {
                $query->where('tenant_id', $normalizedTenant);
            } else {
                $query->whereNull('tenant_id');
            }

            $query->where(static function ($nested) use ($userType, $userId, $guestEmailHashes): void {
                if ($userType !== null && $userId !== null) {
                    $nested->orWhere(static function ($submitter) use ($userType, $userId): void {
                        $submitter->where('submitter_type', $userType)
                            ->where('submitter_id', $userId);
                    })->orWhere(static function ($subj) use ($userType, $userId): void {
                        $subj->where('subject_type', $userType)
                            ->where('subject_id', $userId);
                    });
                }

                if ($guestEmailHashes !== []) {
                    $nested->orWhereIn('guest_email_hash', $guestEmailHashes);
                }
            });

            foreach ($query->pluck('id') as $subId) {
                if (is_string($subId) && $subId !== '') {
                    $seen[$subId] = true;
                }
            }
        }

        $ids = array_keys($seen);
        sort($ids);

        return $ids;
    }

    private function findRecord(string $id, ?string $tenantId): ?FormIdempotencyRecord
    {
        if (! Schema::hasTable(FormIdempotencyRecord::configuredTable())) {
            return null;
        }

        return FormIdempotencyRecord::query()
            ->forTenant($tenantId)
            ->whereKey($id)
            ->first();
    }

    private function requireRecord(Model $record): FormIdempotencyRecord
    {
        if (! $record instanceof FormIdempotencyRecord) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormIdempotencyRecord::class.'.');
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
