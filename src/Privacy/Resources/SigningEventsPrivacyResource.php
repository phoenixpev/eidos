<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormSigningEvent;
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
use LogicException;

/**
 * Privacy resource for the append-only HKDF hash-chained `form_signing_events` ledger.
 *
 * DSR erasure retains rows untouched (`withheld` / `immutable_audit_chain`) so the
 * cryptographic audit chain is never broken; signer PII is anonymised on `form_signing_signers`.
 */
final class SigningEventsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const string RESOURCE_NAME = 'form_signing_events';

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
        return false;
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
        return false;
    }

    /**
     * @return Builder<FormSigningEvent>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormSigningEvent> $query */
        $query = FormSigningEvent::query()->withoutTenantScope();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        $query->where('created_at', '<=', $cutoff);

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
        $event = $this->requireEvent($record);

        DB::transaction(function () use ($event): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                (string) $event->id,
                $event->tenant_id,
            );
            DB::table(FormSigningEvent::configuredTable())->where('id', $event->id)->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        throw new LogicException('Signing audit events are immutable and cannot be anonymised in place without breaking the hash chain.');
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void
    {
        throw new LogicException('Signing audit events are immutable and cannot have individual fields purged.');
    }

    public function legalHoldKey(Model $record): LegalHoldSubjectRef
    {
        $event = $this->requireEvent($record);

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($event->tenant_id),
            formKey: null,
            submissionId: null,
            subjectHashes: [],
            resource: self::RESOURCE_NAME,
            recordId: (string) $event->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormSigningEvent::configuredTable())) {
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

        $signerIds = [];
        foreach ($index->groupedByRecord(SigningSignersPrivacyResource::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            if ($entry['recordId'] !== '') {
                $signerIds[] = $entry['recordId'];
            }
        }
        $signerIds = array_values(array_unique($signerIds));

        if ($signerIds !== []) {
            foreach (array_chunk($signerIds, 500) as $chunk) {
                $query = FormSigningEvent::query()
                    ->withoutTenantScope()
                    ->whereIn('signer_id', $chunk);
                $normalizedTenant !== null
                    ? $query->where('tenant_id', $normalizedTenant)
                    : $query->whereNull('tenant_id');

                foreach ($query->get(['id']) as $row) {
                    $key = (string) $row->id;
                    if (! isset($matches[$key])) {
                        $matches[$key] = [
                            'role' => 'subject',
                            'fieldPaths' => ['signer_id'],
                            'matchedBy' => 'signer_id',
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

        $ids = array_map('intval', array_keys($matches));
        sort($ids);

        return LazyCollection::make(function () use ($ids, $matches, $normalizedTenant) {
            foreach (array_chunk($ids, 500) as $idChunk) {
                $query = FormSigningEvent::query()
                    ->withoutTenantScope()
                    ->whereIn('id', $idChunk);
                $normalizedTenant !== null
                    ? $query->where('tenant_id', $normalizedTenant)
                    : $query->whereNull('tenant_id');

                foreach ($query->lazyById(200) as $event) {
                    $idKey = (string) $event->id;
                    $match = $matches[$idKey] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $idKey,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $event->tenant_id,
                        formKey: null,
                        submissionId: null,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        if (! Schema::hasTable(FormSigningEvent::configuredTable()) || ! ctype_digit($ref->recordId)) {
            return;
        }

        $event = FormSigningEvent::query()
            ->forTenant($ref->tenantId)
            ->whereKey((int) $ref->recordId)
            ->first();

        if (! $event instanceof FormSigningEvent) {
            return;
        }

        $writer->addJson("signing_events/{$event->id}.json", [
            'id' => $event->id,
            'envelope_id' => $event->envelope_id,
            'signer_id' => $event->signer_id,
            'type' => $event->type,
            'actor_label' => $event->actor_label,
            'meta' => $event->meta,
            'prev_hash' => $event->prev_hash,
            'hash' => $event->hash,
            'created_at' => $event->created_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'withheld',
            fieldPaths: $ref->matchedFieldPaths,
            reason: 'immutable_audit_chain',
            tenantId: $ref->tenantId,
            formKey: $ref->formKey,
            matchedBy: $ref->matchedBy,
        );
    }

    public function erase(ErasurePlanItem $item): ErasureOutcome
    {
        return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
    }

    private function requireEvent(Model $record): FormSigningEvent
    {
        if (! $record instanceof FormSigningEvent) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormSigningEvent::class.'.');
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
