<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormAiRun;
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
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

final class AiRunsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const string RESOURCE_NAME = 'form_ai_runs';

    public function __construct(
        private readonly ?SubjectNormalizer $normalizer = null,
        private readonly ?PrivacyManager $privacy = null,
        ?Container $container = null,
    ) {
        // Ignore boot-time container capture for Octane safety.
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
        $days = 90;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.ai.log.retention_days', 90);
            if (is_int($raw) && $raw >= 0) {
                $days = $raw;
            } elseif (is_numeric($raw) && (int) $raw >= 0) {
                $days = (int) $raw;
            }
        }

        return RetentionPolicy::days($days)->from(RetentionAnchor::createdAt());
    }

    public function supportsAnonymise(): bool
    {
        return true;
    }

    /**
     * @return Builder<FormAiRun>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormAiRun> $query */
        $query = FormAiRun::query();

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
                $scope->whereNotNull('payload')
                    ->orWhereNotNull('actor_id')
                    ->orWhereNotNull('actor_type');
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
        return [];
    }

    public function delete(Model $record): void
    {
        $run = $this->requireRun($record);

        DB::transaction(function () use ($run): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $run->id,
                $run->tenant_id,
            );
            $run->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $run = $this->requireRun($record);
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        DB::transaction(function () use ($run, $now): void {
            // Query builder update writes SQL NULL for encrypted payload instead of ciphertext of null.
            DB::table($run->getTable())
                ->where('id', $run->id)
                ->update([
                    'payload' => null,
                    'actor_type' => null,
                    'actor_id' => null,
                    'updated_at' => $now,
                ]);

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $run->id,
                $run->tenant_id,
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
        $run = $this->requireRun($record);
        $hashes = [];

        if ($run->actor_type !== null && $run->actor_id !== null) {
            $hashes[] = [
                'type' => 'actor',
                'hash' => hash('sha256', $run->actor_type.':'.$run->actor_id),
            ];
        }

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($run->tenant_id),
            formKey: $run->form_key,
            submissionId: $run->submission_id,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $run->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormAiRun::configuredTable())) {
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

        $actorType = $subject->userType();
        $actorId = $subject->userId();
        if ($actorType !== null && $actorType !== '' && $actorId !== null && $actorId !== '') {
            $actorQuery = FormAiRun::query()
                ->where('actor_type', $actorType)
                ->where('actor_id', (string) $actorId);
            if ($normalizedTenant !== null) {
                $actorQuery->where('tenant_id', $normalizedTenant);
            } else {
                $actorQuery->whereNull('tenant_id');
            }

            foreach ($actorQuery->get(['id']) as $row) {
                if (! isset($matches[$row->id])) {
                    $matches[$row->id] = [
                        'role' => 'subject',
                        'fieldPaths' => [],
                        'matchedBy' => 'actor',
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
                $query = FormAiRun::query()->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $query->where('tenant_id', $normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $run) {
                    $match = $matches[$run->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $run->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $run->tenant_id,
                        formKey: $run->form_key,
                        submissionId: $run->submission_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $run = $this->findRun($ref->recordId, $ref->tenantId);
        if ($run === null) {
            return;
        }

        $writer->addJson("ai_runs/{$run->id}.json", [
            'id' => $run->id,
            'form_key' => $run->form_key,
            'field_path' => $run->field_path,
            'capability' => $run->capability,
            'driver' => $run->driver,
            'model' => $run->model,
            'status' => $run->status,
            'error_code' => $run->error_code,
            'input_hash' => $run->input_hash,
            'input_chars' => $run->input_chars,
            'input_bytes' => $run->input_bytes,
            'proposed_paths' => $run->proposed_paths,
            'applied_paths' => $run->applied_paths,
            'confidence_avg' => $run->confidence_avg,
            'latency_ms' => $run->latency_ms,
            'submission_id' => $run->submission_id,
            'created_at' => $run->created_at?->toIso8601String(),
            'updated_at' => $run->updated_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        $action = $strategy === ErasureStrategy::Delete ? 'delete' : 'anonymise';

        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: $action,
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

        $run = $this->findRun($item->recordId, $item->tenantId);
        if ($run === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        if ($item->action === 'delete') {
            $this->delete($run);

            return new ErasureOutcome(self::RESOURCE_NAME, $run->id, 'deleted');
        }

        $this->anonymise($run, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $run->id, 'anonymised');
    }

    private function findRun(string $id, ?string $tenantId): ?FormAiRun
    {
        $query = FormAiRun::query()->whereKey($id);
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

    private function requireRun(Model $record): FormAiRun
    {
        if (! $record instanceof FormAiRun) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormAiRun::class.'.');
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
