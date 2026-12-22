<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Access\Models\FormSubmissionClaim;
use Eidos\Forms\Access\OnePerEmailConstraint;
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
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use LogicException;

final class SubmissionClaimsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_submission_claims';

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
        return false;
    }

    /**
     * @return Builder<FormSubmissionClaim>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormSubmissionClaim> $query */
        $query = FormSubmissionClaim::query();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        $anchor = $policy->getAnchor(RetentionAnchor::createdAt());
        $column = $anchor->column === RetentionAnchor::UPDATED_AT ? 'updated_at' : 'claimed_at';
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
        $claim = $this->requireClaim($record);

        DB::transaction(function () use ($claim): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                (string) $claim->id,
                $claim->tenant_id,
            );
            $claim->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        throw new LogicException('Submission claims do not support anonymisation; delete expired or erased claims instead.');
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
        $claim = $this->requireClaim($record);
        $normalizedTenant = TenantContext::normalize($claim->tenant_id);
        $claimType = strtolower(trim($claim->claim_type));
        $hashes = [];
        if ($claimType !== '' && $claim->claim_hash !== '') {
            $hashes[] = [
                'type' => $claimType,
                'hash' => $claim->claim_hash,
            ];
        }
        $recordId = (string) $claim->id;
        $hashes = $this->mergeIndexHashes($hashes, $normalizedTenant, $recordId);

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $claim->form_key,
            submissionId: $claim->submission_id,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $recordId,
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

        $claimPairs = $this->buildClaimPairs($subject);
        if ($claimPairs !== []) {
            $directQuery = FormSubmissionClaim::query();
            if ($normalizedTenant !== null) {
                $directQuery->forTenant($normalizedTenant);
            } else {
                $directQuery->whereNull('tenant_id');
            }

            $directQuery->where(static function (Builder $group) use ($claimPairs): void {
                foreach ($claimPairs as $pair) {
                    $group->orWhere(static function (Builder $entry) use ($pair): void {
                        $entry->where('claim_type', $pair['type'])
                            ->where('claim_hash', $pair['hash']);
                    });
                }
            });

            foreach ($directQuery->get(['id']) as $row) {
                $recordId = (string) $row->id;
                if (! isset($matches[$recordId])) {
                    $matches[$recordId] = [
                        'role' => 'subject',
                        'fieldPaths' => [],
                        'matchedBy' => 'claim_hash',
                    ];
                } else {
                    $matches[$recordId]['role'] = 'subject';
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
                $query = FormSubmissionClaim::query()->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $query->forTenant($normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $claim) {
                    $recordId = (string) $claim->id;
                    $match = $matches[$recordId] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $recordId,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $claim->tenant_id,
                        formKey: $claim->form_key,
                        submissionId: $claim->submission_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $claim = $this->findClaim($ref->recordId, $ref->tenantId);
        if ($claim === null) {
            return;
        }

        // Never export claim_hash or scope_hash.
        $writer->addJson("submission_claims/{$claim->id}.json", [
            'id' => $claim->id,
            'form_key' => $claim->form_key,
            'claim_type' => $claim->claim_type,
            'submission_id' => $claim->submission_id,
            'claimed_at' => $claim->claimed_at->toIso8601String(),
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

        $claim = $this->findClaim($item->recordId, $item->tenantId);
        if ($claim === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        $this->delete($claim);

        return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
    }

    /**
     * @return list<array{type: string, hash: string}>
     */
    private function buildClaimPairs(SubjectIdentity $subject): array
    {
        $identifiers = $subject->identifiers();
        if ($identifiers === []) {
            return [];
        }

        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
        $seen = [];
        $pairs = [];

        foreach ($identifiers as $entry) {
            $type = $entry['type'];
            $value = $entry['value'];
            $candidates = [];

            if ($type === SubjectIdentifierType::Email->value) {
                $candidates[] = OnePerEmailConstraint::normalizeEmail($value, false);
                $canonical = OnePerEmailConstraint::normalizeEmail($value, true);
                if ($canonical !== $candidates[0]) {
                    $candidates[] = $canonical;
                }
            } elseif ($type === SubjectIdentifierType::Phone->value) {
                $normalized = OnePerEmailConstraint::normalizePhone($value);
                if ($normalized !== '') {
                    $candidates[] = $normalized;
                }
            } else {
                continue;
            }

            foreach ($candidates as $normalized) {
                if ($normalized === '') {
                    continue;
                }

                $hash = hash_hmac('sha256', $type.':'.$normalized, $key);
                $dedupeKey = $type.'|'.$hash;
                if (! isset($seen[$dedupeKey])) {
                    $seen[$dedupeKey] = true;
                    $pairs[] = ['type' => $type, 'hash' => $hash];
                }
            }
        }

        return $pairs;
    }

    private function findClaim(string $id, ?string $tenantId): ?FormSubmissionClaim
    {
        if (! ctype_digit($id)) {
            return null;
        }

        $query = FormSubmissionClaim::query()->whereKey((int) $id);
        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        return $query->first();
    }

    private function requireClaim(Model $record): FormSubmissionClaim
    {
        if (! $record instanceof FormSubmissionClaim) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormSubmissionClaim::class.'.');
        }

        return $record;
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
