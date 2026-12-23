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
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Timers\Models\FormTimedSession;
use Eidos\Forms\Timers\TimerService;
use Eidos\Forms\Timers\TimerStatus;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

final class TimedSessionsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_timed_sessions';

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
        return true;
    }

    public function supportsTenantScope(): bool
    {
        return true;
    }

    public function defaultPolicy(): RetentionPolicy
    {
        $ttlDays = 30;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.drafts.ttl_days', 30);
            if (is_int($raw) && $raw >= 0) {
                $ttlDays = $raw;
            } elseif (is_numeric($raw) && (int) $raw >= 0) {
                $ttlDays = (int) $raw;
            }
        }

        return RetentionPolicy::days($ttlDays)->from(RetentionAnchor::updatedAt());
    }

    public function supportsAnonymise(): bool
    {
        return true;
    }

    /**
     * @return Builder<FormTimedSession>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormTimedSession> $query */
        $query = FormTimedSession::query();

        if ($tenantId !== null) {
            $normalized = TenantContext::normalize($tenantId);
            if ($normalized !== null) {
                $query->where('tenant_id', $normalized);
            } else {
                $query->whereNull('tenant_id');
            }
        }

        // Never delete or anonymise actively running timers during retention sweeps.
        $query->where('status', '!=', TimerStatus::Running->value);

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where(static function (Builder $scope): void {
                $scope->whereNotNull('committed_values')
                    ->orWhere('session_ref', 'not like', self::ERASED_REF_PREFIX.'%');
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
        $session = $this->requireSession($record);

        DB::transaction(function () use ($session): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $session->id,
                $session->tenant_id,
            );
            $session->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $session = $this->requireSession($record);
        $erasedRef = self::ERASED_REF_PREFIX.hash('sha256', $session->id);
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        DB::transaction(function () use ($session, $erasedRef, $now): void {
            // Query builder write ensures SQL NULL for encrypted committed_values and preserves scope_hash uniqueness.
            DB::table($session->getTable())
                ->where('id', $session->id)
                ->update([
                    'committed_values' => null,
                    'session_ref' => $erasedRef,
                    'updated_at' => $now,
                ]);

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $session->id,
                $session->tenant_id,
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
        $session = $this->requireSession($record);
        $normalizedTenant = TenantContext::normalize($session->tenant_id);
        $hashes = $session->session_ref !== '' && ! str_starts_with($session->session_ref, self::ERASED_REF_PREFIX)
            ? [['type' => 'session_ref', 'hash' => $session->session_ref]]
            : [];

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $session->form_key,
            submissionId: null,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $session->id,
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

        if ($ownerKey !== null) {
            $sessionRef = TimerService::sessionRefFromOwnerKey($ownerKey);
            $ownerQuery = FormTimedSession::query()->where('session_ref', $sessionRef);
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
                        'matchedBy' => 'session_ref',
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
                $query = FormTimedSession::query()->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $query->where('tenant_id', $normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $session) {
                    $match = $matches[$session->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $session->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $session->tenant_id,
                        formKey: $session->form_key,
                        submissionId: null,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $session = $this->findSession($ref->recordId, $ref->tenantId);
        if ($session === null) {
            return;
        }

        // Never export session_ref hash.
        $writer->addJson("timed_sessions/{$session->id}.json", [
            'id' => $session->id,
            'form_key' => $session->form_key,
            'form_version' => $session->form_version,
            'run_key' => $session->run_key,
            'scope' => $session->scope,
            'quiz_attempt_id' => $session->quiz_attempt_id,
            'duration_seconds' => $session->duration_seconds,
            'multiplier' => $session->multiplier,
            'status' => $session->status,
            'started_at' => $session->started_at?->toIso8601String(),
            'deadline_at' => $session->deadline_at?->toIso8601String(),
            'paused_at' => $session->paused_at?->toIso8601String(),
            'expired_at' => $session->expired_at?->toIso8601String(),
            'submitted_at' => $session->submitted_at?->toIso8601String(),
            'paused_seconds' => $session->paused_seconds,
            'pause_count' => $session->pause_count,
            'extensions_used' => $session->extensions_used,
            'committed_values' => $session->committed_values,
            'created_at' => $session->created_at?->toIso8601String(),
            'updated_at' => $session->updated_at?->toIso8601String(),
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
        );
    }

    public function erase(ErasurePlanItem $item): ErasureOutcome
    {
        if ($item->action === 'withheld') {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
        }

        $session = $this->findSession($item->recordId, $item->tenantId);
        if ($session === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'deleted');
        }

        $this->anonymise($session, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $session->id, 'anonymised');
    }

    private function findSession(string $id, ?string $tenantId): ?FormTimedSession
    {
        $query = FormTimedSession::query()->whereKey($id);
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

    private function requireSession(Model $record): FormTimedSession
    {
        if (! $record instanceof FormTimedSession) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormTimedSession::class.'.');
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
