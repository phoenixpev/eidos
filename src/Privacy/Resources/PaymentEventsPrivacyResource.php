<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Payments\Models\FormPayment;
use Eidos\Forms\Payments\Models\FormPaymentEvent;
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

/**
 * Audit-preserving privacy resource for `form_payment_events`.
 *
 * Defaults to a 90-day retention policy that nulls the encrypted `payload`
 * column while retaining the audit row itself.
 */
final class PaymentEventsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const string RESOURCE_NAME = 'form_payment_events';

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
        $days = 90;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.payments.events_retention_days', 90);
            if (is_int($raw) && $raw >= 0) {
                $days = $raw;
            } elseif (is_numeric($raw) && (int) $raw >= 0) {
                $days = (int) $raw;
            }
        }

        return RetentionPolicy::days($days)->from(RetentionAnchor::createdAt())->anonymise();
    }

    public function supportsAnonymise(): bool
    {
        return true;
    }

    /**
     * @return Builder<FormPaymentEvent>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormPaymentEvent> $query */
        $query = FormPaymentEvent::query();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->whereNotNull('payload');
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
        $event = $this->requireEvent($record);

        DB::transaction(function () use ($event): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $event->id,
                $event->tenant_id,
            );
            $event->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $event = $this->requireEvent($record);

        DB::transaction(function () use ($event): void {
            $event->payload = null;
            $event->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $event->id,
                $event->tenant_id,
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
        $event = $this->requireEvent($record);

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($event->tenant_id),
            formKey: null,
            submissionId: null,
            subjectHashes: [],
            resource: self::RESOURCE_NAME,
            recordId: $event->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormPaymentEvent::configuredTable())) {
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

        $paymentIds = [];
        foreach ($index->groupedByRecord(PaymentsPrivacyResource::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            if ($entry['recordId'] !== '') {
                $paymentIds[$entry['recordId']] = true;
            }
        }

        if ($paymentIds !== [] && Schema::hasTable(FormPayment::configuredTable())) {
            foreach (array_chunk(array_keys($paymentIds), 500) as $chunk) {
                $rows = FormPaymentEvent::query()
                    ->forTenant($normalizedTenant)
                    ->whereIn('payment_id', $chunk)
                    ->get(['id']);
                foreach ($rows as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['payload'],
                            'matchedBy' => 'payment_id',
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
                $query = FormPaymentEvent::query()
                    ->forTenant($normalizedTenant)
                    ->whereIn('id', $idChunk);

                foreach ($query->lazyById(200) as $event) {
                    $match = $matches[$event->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $event->id,
                        role: $match['role'],
                        matchedFieldPaths: ['payload'],
                        tenantId: $event->tenant_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $event = $this->findEvent($ref->recordId, $ref->tenantId);
        if ($event === null) {
            return;
        }

        // Exclude raw encrypted payload (may contain billing/gateway internals).
        $writer->addJson("payment_events/{$event->id}.json", [
            'id' => $event->id,
            'gateway' => $event->gateway,
            'event_id' => $event->event_id,
            'type' => $event->type,
            'payment_id' => $event->payment_id,
            'processed_at' => $event->processed_at?->toIso8601String(),
            'created_at' => $event->created_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'anonymise',
            fieldPaths: ['payload'],
            tenantId: $ref->tenantId,
            matchedBy: $ref->matchedBy,
        );
    }

    public function erase(ErasurePlanItem $item): ErasureOutcome
    {
        if ($item->action === 'withheld') {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
        }

        $event = $this->findEvent($item->recordId, $item->tenantId);
        if ($event === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'anonymised');
        }

        $this->anonymise($event, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $event->id, 'anonymised');
    }

    private function findEvent(string $id, ?string $tenantId): ?FormPaymentEvent
    {
        if (! Schema::hasTable(FormPaymentEvent::configuredTable())) {
            return null;
        }

        return FormPaymentEvent::query()
            ->forTenant($tenantId)
            ->whereKey($id)
            ->first();
    }

    private function requireEvent(Model $record): FormPaymentEvent
    {
        if (! $record instanceof FormPaymentEvent) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormPaymentEvent::class.'.');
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
