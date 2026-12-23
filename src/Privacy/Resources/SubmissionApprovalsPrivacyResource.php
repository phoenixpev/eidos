<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormSubmissionApproval;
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
use InvalidArgumentException;

final class SubmissionApprovalsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_submission_approvals';

    private const ANONYMISED_PREFIX = 'anon:';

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
     * @return Builder<FormSubmissionApproval>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormSubmissionApproval> $query */
        $query = FormSubmissionApproval::query()->withoutGlobalScope('tenant');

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
                $nested->where('approver_id', 'not like', self::ANONYMISED_PREFIX.'%')
                    ->orWhereNotNull('comment');
            });
        }

        $anchor = $policy->getAnchor(RetentionAnchor::createdAt());
        $column = $anchor->column === RetentionAnchor::UPDATED_AT ? 'updated_at' : 'decided_at';
        $query->where($column, '<=', $cutoff);

        return $query;
    }

    /**
     * @return iterable<StoredFileRef>
     */
    public function files(Model $record): iterable
    {
        unset($record);

        return [];
    }

    public function delete(Model $record): void
    {
        $approval = $this->requireApproval($record);

        DB::transaction(function () use ($approval): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $approval->id,
                $approval->tenant_id,
            );
            $approval->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        unset($plan);
        $approval = $this->requireApproval($record);

        // Include record ULID so the (submission_id, stage, round, approver_type, approver_id) unique index never collides.
        DB::transaction(function () use ($approval): void {
            $approval->forceFill([
                'approver_id' => self::ANONYMISED_PREFIX.$approval->id,
                'comment' => null,
            ])->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $approval->id,
                $approval->tenant_id,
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
        $approval = $this->requireApproval($record);
        $hashes = [];

        if ($approval->approver_id !== '' && ! str_starts_with($approval->approver_id, self::ANONYMISED_PREFIX)) {
            $hashes[] = [
                'type' => SubjectIdentifierType::UserId->value,
                'hash' => $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $approval->approver_id),
            ];
        }

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($approval->tenant_id),
            formKey: null,
            submissionId: $approval->submission_id,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $approval->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable((new FormSubmissionApproval)->getTable())) {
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
            $approverQuery = FormSubmissionApproval::query()
                ->withoutGlobalScope('tenant')
                ->where('approver_type', $userType)
                ->where('approver_id', $userId);
            if ($normalizedTenant !== null) {
                $approverQuery->where('tenant_id', $normalizedTenant);
            } else {
                $approverQuery->whereNull('tenant_id');
            }

            foreach ($approverQuery->get(['id']) as $row) {
                $matches[$row->id] = [
                    'role' => 'subject',
                    'fieldPaths' => [],
                    'matchedBy' => 'approver',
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
                $query = FormSubmissionApproval::query()
                    ->withoutGlobalScope('tenant')
                    ->whereIn('id', $idChunk)
                    ->orderBy('id');
                if ($normalizedTenant !== null) {
                    $query->where('tenant_id', $normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->get(['id', 'tenant_id', 'submission_id']) as $row) {
                    $match = $matches[$row->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $row->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $row->tenant_id,
                        submissionId: $row->submission_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $row = $this->findApproval($ref->recordId, $ref->tenantId);
        if ($row === null) {
            return;
        }

        $writer->addJson("submission_approvals/{$row->id}.json", [
            'id' => $row->id,
            'submission_id' => $row->submission_id,
            'stage' => $row->stage,
            'round' => $row->round,
            'decision' => $row->decision,
            'comment' => $row->comment,
            'decided_at' => $row->decided_at->toIso8601String(),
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
            tenantId: $ref->tenantId,
            submissionId: $ref->submissionId,
            matchedBy: $ref->matchedBy,
        );
    }

    public function erase(ErasurePlanItem $item): ErasureOutcome
    {
        if ($item->action === 'withheld') {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
        }

        $row = $this->findApproval($item->recordId, $item->tenantId);
        if ($row === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        if ($item->action === 'anonymise' || $item->action === 'purge_fields') {
            $this->anonymise($row, AnonymisationPlan::make(Anonymiser::null()));

            return new ErasureOutcome(self::RESOURCE_NAME, $row->id, 'anonymised');
        }

        $this->delete($row);

        return new ErasureOutcome(self::RESOURCE_NAME, $row->id, 'deleted');
    }

    private function findApproval(string $id, ?string $tenantId): ?FormSubmissionApproval
    {
        $query = FormSubmissionApproval::query()->withoutGlobalScope('tenant')->whereKey($id);
        if ($tenantId !== null) {
            $query->where('tenant_id', TenantContext::normalize($tenantId));
        } else {
            $query->whereNull('tenant_id');
        }

        $row = $query->first();

        return $row instanceof FormSubmissionApproval ? $row : null;
    }

    private function requireApproval(Model $record): FormSubmissionApproval
    {
        if (! $record instanceof FormSubmissionApproval) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormSubmissionApproval::class.'.');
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
