<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormSigningEnvelope;
use Eidos\Forms\Models\FormSigningEvent;
use Eidos\Forms\Models\FormSigningSigner;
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
use Eidos\Forms\Signing\SigningAuditLog;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

final class SigningEnvelopesPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const string RESOURCE_NAME = 'form_signing_envelopes';

    public function __construct(
        private readonly ?SubjectNormalizer $normalizer = null,
        private readonly ?PrivacyManager $privacy = null,
        ?Container $container = null,
    ) {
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
        $days = 2555;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.signing.retention_days', 2555);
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
     * @return Builder<FormSigningEnvelope>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormSigningEnvelope> $query */
        $query = FormSigningEnvelope::query()->withoutTenantScope();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where(static function (Builder $scope): void {
                $scope->whereIn('status', FormSigningEnvelope::ACTIVE_STATUSES)
                    ->orWhereNotNull('void_reason');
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
        $envelope = $this->requireEnvelope($record);

        DB::transaction(function () use ($envelope): void {
            if (Schema::hasTable(FormSigningSigner::configuredTable())) {
                FormSigningSigner::query()
                    ->forTenant($envelope->tenant_id)
                    ->where('envelope_id', $envelope->id)
                    ->delete();
            }

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $envelope->id,
                $envelope->tenant_id,
            );
            $envelope->delete();
        });
    }

    /**
     * Void active/paused envelopes (safely rewriting `envelope_key` within 128 chars),
     * invalidate all signer bearer tokens, and clear `void_reason` while preserving the audit chain.
     */
    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $envelope = $this->requireEnvelope($record);
        $now = CarbonImmutable::now('UTC');

        DB::transaction(function () use ($envelope, $now): void {
            $locked = FormSigningEnvelope::query()
                ->withoutTenantScope()
                ->whereKey($envelope->id)
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof FormSigningEnvelope) {
                return;
            }

            $wasActive = $locked->isActive() || (
                $locked->status === FormSigningEnvelope::STATUS_DECLINED
                && ! str_contains($locked->envelope_key, FormSigningEnvelope::CLOSED_MARKER)
            );

            if ($wasActive) {
                $locked->status = FormSigningEnvelope::STATUS_VOIDED;
                $locked->voided_at ??= $now;
                $locked->envelope_key = FormSigningEnvelope::buildClosedKey($locked->envelope_key, $locked->id);
            }

            $locked->void_reason = null;
            $locked->save();

            if (Schema::hasTable(FormSigningSigner::configuredTable())) {
                FormSigningSigner::query()
                    ->withoutTenantScope()
                    ->where('envelope_id', $locked->id)
                    ->whereNotNull('selector')
                    ->update([
                        'selector' => null,
                        'verifier_hash' => null,
                        'updated_at' => $now->toDateTimeString(),
                    ]);
            }

            if ($wasActive && Schema::hasTable(FormSigningEvent::configuredTable())) {
                $auditLog = new SigningAuditLog($this->resolveContainer());
                $auditLog->append(
                    envelope: $locked,
                    type: FormSigningEvent::TYPE_VOIDED,
                    actorLabel: 'system',
                    meta: ['erasure' => true],
                );
            }

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $locked->id,
                $locked->tenant_id,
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
        $envelope = $this->requireEnvelope($record);

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($envelope->tenant_id),
            formKey: null,
            submissionId: $envelope->submission_id,
            subjectHashes: [],
            resource: self::RESOURCE_NAME,
            recordId: $envelope->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormSigningEnvelope::configuredTable())) {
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

        $submissionIds = [];
        foreach ($index->groupedByRecord(SubmissionsPrivacyResource::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            if ($entry['role'] === 'subject' && $entry['recordId'] !== '') {
                $submissionIds[] = $entry['recordId'];
            }
        }
        $submissionIds = array_values(array_unique($submissionIds));

        if ($submissionIds !== []) {
            foreach (array_chunk($submissionIds, 500) as $chunk) {
                $query = FormSigningEnvelope::query()
                    ->withoutTenantScope()
                    ->whereIn('submission_id', $chunk);
                $normalizedTenant !== null
                    ? $query->where('tenant_id', $normalizedTenant)
                    : $query->whereNull('tenant_id');

                foreach ($query->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['submission_id'],
                            'matchedBy' => 'submission_id',
                        ];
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
                $query = FormSigningEnvelope::query()
                    ->withoutTenantScope()
                    ->whereIn('id', $idChunk);
                $normalizedTenant !== null
                    ? $query->where('tenant_id', $normalizedTenant)
                    : $query->whereNull('tenant_id');

                foreach ($query->lazyById(200) as $envelope) {
                    $match = $matches[$envelope->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $envelope->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $envelope->tenant_id,
                        formKey: null,
                        submissionId: $envelope->submission_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $envelope = $this->findEnvelope($ref->recordId, $ref->tenantId);
        if ($envelope === null) {
            return;
        }

        $writer->addJson("signing_envelopes/{$envelope->id}.json", [
            'id' => $envelope->id,
            'submission_id' => $envelope->submission_id,
            'envelope_key' => $envelope->baseEnvelopeKey(),
            'status' => $envelope->status,
            'current_order' => $envelope->current_order,
            'content_hash' => $envelope->content_hash,
            'expires_at' => $envelope->expires_at->toIso8601String(),
            'completed_at' => $envelope->completed_at?->toIso8601String(),
            'voided_at' => $envelope->voided_at?->toIso8601String(),
            'declined_at' => $envelope->declined_at?->toIso8601String(),
            'created_at' => $envelope->created_at?->toIso8601String(),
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
            reason: 'void_and_preserve_audit_chain',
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

        $envelope = $this->findEnvelope($item->recordId, $item->tenantId);
        if ($envelope === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, $item->action === 'delete' ? 'deleted' : 'anonymised');
        }

        if ($item->action === 'delete') {
            $this->delete($envelope);

            return new ErasureOutcome(self::RESOURCE_NAME, $envelope->id, 'deleted');
        }

        $this->anonymise($envelope, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $envelope->id, 'anonymised');
    }

    private function findEnvelope(string $id, ?string $tenantId): ?FormSigningEnvelope
    {
        if (! Schema::hasTable(FormSigningEnvelope::configuredTable())) {
            return null;
        }

        return FormSigningEnvelope::query()
            ->forTenant($tenantId)
            ->whereKey($id)
            ->first();
    }

    private function requireEnvelope(Model $record): FormSigningEnvelope
    {
        if (! $record instanceof FormSigningEnvelope) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormSigningEnvelope::class.'.');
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
