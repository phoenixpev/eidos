<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Capacity\CapacityService;
use Eidos\Forms\Capacity\Models\FormCapacityClaim;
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
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

final class CapacityClaimsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_capacity_claims';

    private const ERASED_REF_PREFIX = 'erased:';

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
        return false;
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
     * @return Builder<FormCapacityClaim>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormCapacityClaim> $query */
        $query = FormCapacityClaim::query();

        if ($tenantId !== null) {
            $normalized = TenantContext::normalize($tenantId);
            if ($normalized !== null) {
                $query->where('tenant_id', $normalized);
            } else {
                $query->whereNull('tenant_id');
            }
        }

        // Only prune released claims on scheduled retention; DSR erasure releases active claims explicitly.
        $query->where('status', 'released');

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where('claimant_ref', 'not like', self::ERASED_REF_PREFIX.'%');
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
        $claim = $this->requireClaim($record);

        if ($claim->active !== null && $claim->status !== 'released') {
            $this->resolveCapacityService()->store()->release($claim->id, 'erased');
        }

        DB::connection($claim->getConnectionName())->transaction(function () use ($claim): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $claim->id,
                $claim->tenant_id,
            );
            $claim->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $claim = $this->requireClaim($record);

        if ($claim->active !== null && $claim->status !== 'released') {
            $this->resolveCapacityService()->store()->release($claim->id, 'erased');
        }

        $erasedRef = self::ERASED_REF_PREFIX.hash('sha256', $claim->id);
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        DB::connection($claim->getConnectionName())->transaction(function () use ($claim, $erasedRef, $now): void {
            DB::connection($claim->getConnectionName())
                ->table($claim->getTable())
                ->where('id', $claim->id)
                ->update([
                    'claimant_ref' => $erasedRef,
                    'submission_id' => null,
                    'hold_token' => null,
                    'updated_at' => $now,
                ]);

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $claim->id,
                $claim->tenant_id,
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
        $claim = $this->requireClaim($record);
        $normalizedTenant = TenantContext::normalize($claim->tenant_id);
        $hashes = $this->hashesForClaimantRef($claim->claimant_ref);

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: null,
            submissionId: $claim->submission_id,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $claim->id,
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

        $submissionIds = [];
        foreach ($index->groupedByRecord('form_submissions', $hashes, $normalizedTenant) as $entry) {
            if ($entry['role'] === 'subject' && $entry['recordId'] !== '') {
                $submissionIds[$entry['recordId']] = true;
            }
        }

        if ($submissionIds !== []) {
            foreach (array_chunk(array_keys($submissionIds), 500) as $subChunk) {
                $subQuery = FormCapacityClaim::query()->whereIn('submission_id', $subChunk);
                if ($normalizedTenant !== null) {
                    $subQuery->where('tenant_id', $normalizedTenant);
                } else {
                    $subQuery->whereNull('tenant_id');
                }

                foreach ($subQuery->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => [],
                            'matchedBy' => 'submission_id',
                        ];
                    } else {
                        $matches[$row->id]['role'] = 'subject';
                    }
                }
            }
        }

        if ($ownerKey !== null) {
            $ownerQuery = FormCapacityClaim::query()->where('claimant_ref', $ownerKey);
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
                        'matchedBy' => 'claimant_ref',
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
                $query = FormCapacityClaim::query()->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $query->where('tenant_id', $normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $claim) {
                    $match = $matches[$claim->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $claim->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $claim->tenant_id,
                        formKey: null,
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

        // Never export hold_token or claimant_ref.
        $writer->addJson("capacity_claims/{$claim->id}.json", [
            'id' => $claim->id,
            'option_value' => $claim->option_value,
            'claimant_type' => $claim->claimant_type,
            'submission_id' => $claim->submission_id,
            'status' => $claim->status,
            'quantity' => $claim->quantity,
            'waitlist_position' => $claim->waitlist_position,
            'expires_at' => $claim->expires_at?->toIso8601String(),
            'released_at' => $claim->released_at?->toIso8601String(),
            'release_reason' => $claim->release_reason,
            'created_at' => $claim->created_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'anonymise',
            fieldPaths: $ref->matchedFieldPaths,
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

        $claim = $this->findClaim($item->recordId, $item->tenantId);
        if ($claim === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        $this->anonymise($claim, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $claim->id, 'anonymised');
    }

    /**
     * @return list<array{type: string, hash: string}>
     */
    private function hashesForClaimantRef(string $claimantRef): array
    {
        if (str_starts_with($claimantRef, self::ERASED_REF_PREFIX) || ! str_starts_with($claimantRef, 'user:')) {
            return [];
        }

        $userId = trim(substr($claimantRef, 5));
        if ($userId === '') {
            return [];
        }

        return [[
            'type' => SubjectIdentifierType::UserId->value,
            'hash' => $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $userId),
        ]];
    }

    private function findClaim(string $id, ?string $tenantId): ?FormCapacityClaim
    {
        $query = FormCapacityClaim::query()->whereKey($id);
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

    private function requireClaim(Model $record): FormCapacityClaim
    {
        if (! $record instanceof FormCapacityClaim) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormCapacityClaim::class.'.');
        }

        return $record;
    }

    private function resolveCapacityService(): CapacityService
    {
        return $this->resolveContainer()->make(CapacityService::class);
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
