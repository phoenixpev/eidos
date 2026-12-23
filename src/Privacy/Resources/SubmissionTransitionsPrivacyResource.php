<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormSubmissionTransition;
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

final class SubmissionTransitionsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_submission_transitions';

    private const ANONYMISED_LABEL = 'anonymised';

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
     * @return Builder<FormSubmissionTransition>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormSubmissionTransition> $query */
        $query = FormSubmissionTransition::query()->withoutGlobalScope('tenant');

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
                $nested->whereNotNull('actor_id')
                    ->orWhereNotNull('comment')
                    ->orWhere(static function (Builder $label): void {
                        $label->whereNotNull('actor_label')->where('actor_label', '!=', self::ANONYMISED_LABEL);
                    });
            });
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
        unset($record);

        return [];
    }

    public function delete(Model $record): void
    {
        $transition = $this->requireTransition($record);

        DB::transaction(function () use ($transition): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $transition->id,
                $transition->tenant_id,
            );
            $transition->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        unset($plan);
        $transition = $this->requireTransition($record);

        // Update via query builder because the Eloquent model blocks direct updates to append-only rows.
        DB::transaction(function () use ($transition): void {
            DB::table($transition->getTable())
                ->where('id', $transition->id)
                ->update([
                    'actor_type' => null,
                    'actor_id' => null,
                    'actor_label' => self::ANONYMISED_LABEL,
                    'comment' => null,
                    'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
                ]);

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $transition->id,
                $transition->tenant_id,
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
        $transition = $this->requireTransition($record);
        $hashes = [];

        if ($transition->actor_id !== null && trim($transition->actor_id) !== '') {
            $hashes[] = [
                'type' => SubjectIdentifierType::UserId->value,
                'hash' => $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $transition->actor_id),
            ];
        }

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($transition->tenant_id),
            formKey: null,
            submissionId: $transition->submission_id,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $transition->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable((new FormSubmissionTransition)->getTable())) {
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
            $actorQuery = FormSubmissionTransition::query()
                ->withoutGlobalScope('tenant')
                ->where('actor_type', $userType)
                ->where('actor_id', $userId);
            if ($normalizedTenant !== null) {
                $actorQuery->where('tenant_id', $normalizedTenant);
            } else {
                $actorQuery->whereNull('tenant_id');
            }

            foreach ($actorQuery->get(['id']) as $row) {
                $matches[$row->id] = [
                    'role' => 'subject',
                    'fieldPaths' => [],
                    'matchedBy' => 'actor',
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
                $query = FormSubmissionTransition::query()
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
        $row = $this->findTransition($ref->recordId, $ref->tenantId);
        if ($row === null) {
            return;
        }

        $writer->addJson("submission_transitions/{$row->id}.json", [
            'id' => $row->id,
            'submission_id' => $row->submission_id,
            'workflow' => $row->workflow,
            'transition' => $row->transition,
            'from_status' => $row->from_status,
            'to_status' => $row->to_status,
            'stage' => $row->stage,
            'round' => $row->round,
            'actor_label' => $row->actor_label,
            'comment' => $row->comment,
            'created_at' => $row->created_at?->utc()->toIso8601String(),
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

        $row = $this->findTransition($item->recordId, $item->tenantId);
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

    private function findTransition(string $id, ?string $tenantId): ?FormSubmissionTransition
    {
        $query = FormSubmissionTransition::query()->withoutGlobalScope('tenant')->whereKey($id);
        if ($tenantId !== null) {
            $query->where('tenant_id', TenantContext::normalize($tenantId));
        } else {
            $query->whereNull('tenant_id');
        }

        $row = $query->first();

        return $row instanceof FormSubmissionTransition ? $row : null;
    }

    private function requireTransition(Model $record): FormSubmissionTransition
    {
        if (! $record instanceof FormSubmissionTransition) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormSubmissionTransition::class.'.');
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
