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
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\LegalHoldSubjectRef;
use Eidos\Forms\Privacy\Retention\RetentionAnchor;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Retention\StoredFileRef;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Quiz\Models\FormQuizAttempt;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

final class QuizAttemptsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_quiz_attempts';

    private const ERASED_KEY_PREFIX = 'erased:';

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
     * @return Builder<FormQuizAttempt>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormQuizAttempt> $query */
        $query = FormQuizAttempt::query();

        if ($tenantId !== null) {
            $normalized = TenantContext::normalize($tenantId);
            if ($normalized !== null) {
                $query->where('tenant_id', $normalized);
            } else {
                $query->whereNull('tenant_id');
            }
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where(static function (Builder $scope): void {
                $scope->whereNotNull('locked_answers')
                    ->orWhereNotNull('respondent_id')
                    ->orWhere('respondent_key', 'not like', self::ERASED_KEY_PREFIX.'%');
            });
        }

        $anchor = $policy->getAnchor(RetentionAnchor::updatedAt());
        $column = match ($anchor->column) {
            RetentionAnchor::CREATED_AT => 'created_at',
            RetentionAnchor::SUBMITTED_AT => 'submitted_at',
            default => 'updated_at',
        };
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
        $attempt = $this->requireAttempt($record);

        DB::transaction(function () use ($attempt): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $attempt->id,
                $attempt->tenant_id,
            );
            $attempt->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $attempt = $this->requireAttempt($record);
        $erasedKey = self::ERASED_KEY_PREFIX.hash('sha256', $attempt->id);
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        DB::transaction(function () use ($attempt, $erasedKey, $now): void {
            // Query builder write ensures SQL NULL for encrypted locked_answers and leaves scope_hash intact.
            DB::table($attempt->getTable())
                ->where('id', $attempt->id)
                ->update([
                    'locked_answers' => null,
                    'respondent_type' => null,
                    'respondent_id' => null,
                    'respondent_key' => $erasedKey,
                    'updated_at' => $now,
                ]);

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $attempt->id,
                $attempt->tenant_id,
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
        $attempt = $this->requireAttempt($record);
        $normalizedTenant = TenantContext::normalize($attempt->tenant_id);
        $hashes = [];

        if ($attempt->respondent_id !== null && $attempt->respondent_id !== '') {
            $hashes[] = [
                'type' => SubjectIdentifierType::UserId->value,
                'hash' => $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $attempt->respondent_id),
            ];
        }

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $attempt->form_key,
            submissionId: $attempt->submission_id,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $attempt->id,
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
        $userTypes = $this->candidateUserMorphTypes($subject->userType());

        $respondentKeys = [];
        if ($ownerKey !== null) {
            $respondentKeys[] = $ownerKey;
        }
        if ($userId !== null) {
            foreach ($userTypes as $morphType) {
                $respondentKeys[] = "user:{$morphType}:{$userId}";
            }
        }
        foreach ($subject->identifiers() as $entry) {
            if ($entry['type'] === SubjectIdentifierType::Email->value) {
                $respondentKeys[] = 'email:'.hash('sha256', mb_strtolower(trim($entry['value']), 'UTF-8'));
            }
        }
        $respondentKeys = array_values(array_unique($respondentKeys));

        /** @var array<string, array{role: 'subject'|'mention', fieldPaths: list<string>, matchedBy: string}> $matches */
        $matches = [];

        foreach ($index->groupedByRecord(self::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            $matches[$entry['recordId']] = [
                'role' => $entry['role'],
                'fieldPaths' => $entry['fieldPaths'],
                'matchedBy' => 'index',
            ];
        }

        if ($respondentKeys !== [] || ($userId !== null && $userTypes !== [])) {
            $directQuery = FormQuizAttempt::query();
            if ($normalizedTenant !== null) {
                $directQuery->where('tenant_id', $normalizedTenant);
            } else {
                $directQuery->whereNull('tenant_id');
            }

            $directQuery->where(static function (Builder $scope) use ($respondentKeys, $userId, $userTypes): void {
                if ($respondentKeys !== []) {
                    $scope->whereIn('respondent_key', $respondentKeys);
                }

                if ($userId !== null && $userTypes !== []) {
                    $scope->orWhere(static function (Builder $userScope) use ($userId, $userTypes): void {
                        $userScope->where('respondent_id', $userId)
                            ->whereIn('respondent_type', $userTypes);
                    });
                }
            });

            foreach ($directQuery->get(['id']) as $row) {
                if (! isset($matches[$row->id])) {
                    $matches[$row->id] = [
                        'role' => 'subject',
                        'fieldPaths' => [],
                        'matchedBy' => 'respondent',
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
                $query = FormQuizAttempt::query()->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $query->where('tenant_id', $normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $attempt) {
                    $match = $matches[$attempt->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $attempt->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $attempt->tenant_id,
                        formKey: $attempt->form_key,
                        submissionId: $attempt->submission_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $attempt = $this->findAttempt($ref->recordId, $ref->tenantId);
        if ($attempt === null) {
            return;
        }

        // Never export respondent_key, seed, or locked_answers (which may contain cached check feedback).
        $writer->addJson("quiz_attempts/{$attempt->id}.json", [
            'id' => $attempt->id,
            'form_key' => $attempt->form_key,
            'form_version' => $attempt->form_version,
            'attempt_number' => $attempt->attempt_number,
            'status' => $attempt->status,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'graded_at' => $attempt->graded_at?->toIso8601String(),
            'deadline_at' => $attempt->deadline_at?->toIso8601String(),
            'score_raw' => $attempt->score_raw,
            'score_max' => $attempt->score_max,
            'score_percent' => $attempt->score_percent,
            'passed' => $attempt->passed,
            'question_results' => $attempt->question_results,
            'submission_id' => $attempt->submission_id,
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

        $attempt = $this->findAttempt($item->recordId, $item->tenantId);
        if ($attempt === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        $this->anonymise($attempt, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $attempt->id, 'anonymised');
    }

    /**
     * @return list<string>
     */
    private function candidateUserMorphTypes(?string $userType): array
    {
        if ($userType === null || trim($userType) === '') {
            return [];
        }

        $trimmed = trim($userType);
        $types = [$trimmed];
        $morphAlias = array_search($trimmed, Relation::morphMap(), true);
        if (is_string($morphAlias) && $morphAlias !== '' && ! in_array($morphAlias, $types, true)) {
            $types[] = $morphAlias;
        }

        return $types;
    }

    private function findAttempt(string $id, ?string $tenantId): ?FormQuizAttempt
    {
        $query = FormQuizAttempt::query()->whereKey($id);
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

    private function requireAttempt(Model $record): FormQuizAttempt
    {
        if (! $record instanceof FormQuizAttempt) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormQuizAttempt::class.'.');
        }

        return $record;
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
