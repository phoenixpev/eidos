<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Payments\Models\FormPayment;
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
 * Financial-hold-aware privacy resource for `form_payments`.
 *
 * Retains financial ledger columns (`amount`, `currency`, `status`,
 * `gateway_intent_id`, `submission_id`) under statutory/legal hold while
 * scrubbing non-ledger fields (`metadata`, `return_to`, `last_error_code`).
 */
final class PaymentsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const string RESOURCE_NAME = 'form_payments';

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
        $days = 2555; // 7-year default financial record retention
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.payments.retention_days', 2555);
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
     * @return Builder<FormPayment>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormPayment> $query */
        $query = FormPayment::query();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where(static function (Builder $scope): void {
                $scope->whereNotNull('metadata')
                    ->orWhereNotNull('return_to')
                    ->orWhereNotNull('last_error_code');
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
        $payment = $this->requirePayment($record);

        DB::transaction(function () use ($payment): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $payment->id,
                $payment->tenant_id,
            );
            $payment->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $payment = $this->requirePayment($record);

        DB::transaction(function () use ($payment): void {
            $payment->return_to = null;
            $payment->last_error_code = null;
            $payment->metadata = null;
            $payment->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $payment->id,
                $payment->tenant_id,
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
        $payment = $this->requirePayment($record);

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($payment->tenant_id),
            formKey: $payment->form_key,
            submissionId: $payment->submission_id,
            subjectHashes: [],
            resource: self::RESOURCE_NAME,
            recordId: $payment->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormPayment::configuredTable())) {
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
                $submissionIds[$entry['recordId']] = true;
            }
        }

        $submissionsTable = (new FormSubmission)->getTable();
        $userType = $subject->userType();
        $userId = $subject->userId();
        if ($userType !== null && $userId !== null && Schema::hasTable($submissionsTable)) {
            $subQuery = DB::table($submissionsTable);
            if ($normalizedTenant !== null) {
                $subQuery->where('tenant_id', $normalizedTenant);
            } else {
                $subQuery->whereNull('tenant_id');
            }
            $subQuery->where(static function ($nested) use ($userType, $userId): void {
                $nested->where(static function ($q) use ($userType, $userId): void {
                    $q->where('submitter_type', $userType)->where('submitter_id', $userId);
                })->orWhere(static function ($q) use ($userType, $userId): void {
                    $q->where('subject_type', $userType)->where('subject_id', $userId);
                });
            });

            foreach ($subQuery->pluck('id') as $subId) {
                if (is_string($subId) && $subId !== '') {
                    $submissionIds[$subId] = true;
                }
            }
        }

        if ($submissionIds !== []) {
            foreach (array_chunk(array_keys($submissionIds), 500) as $chunk) {
                $rows = FormPayment::query()
                    ->forTenant($normalizedTenant)
                    ->whereIn('submission_id', $chunk)
                    ->get(['id']);
                foreach ($rows as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['metadata', 'return_to', 'last_error_code'],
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
                $query = FormPayment::query()
                    ->forTenant($normalizedTenant)
                    ->whereIn('id', $idChunk);

                foreach ($query->lazyById(200) as $payment) {
                    $match = $matches[$payment->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $payment->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'] !== [] ? $match['fieldPaths'] : ['metadata'],
                        tenantId: $payment->tenant_id,
                        formKey: $payment->form_key,
                        submissionId: $payment->submission_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $payment = $this->findPayment($ref->recordId, $ref->tenantId);
        if ($payment === null) {
            return;
        }

        $writer->addJson("payments/{$payment->id}.json", [
            'id' => $payment->id,
            'form_key' => $payment->form_key,
            'field_path' => $payment->field_path,
            'gateway' => $payment->gateway,
            'status' => $payment->status->value,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'amount_refunded' => $payment->amount_refunded,
            'submission_id' => $payment->submission_id,
            'submission_reference' => $payment->submission_reference,
            'consumed_at' => $payment->consumed_at?->toIso8601String(),
            'created_at' => $payment->created_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        $container = $this->resolveContainer();
        $financialHold = $container->bound('config')
            && $container->make('config')->get('form-builder.payments.financial_hold', false) === true;

        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: $financialHold ? 'withheld' : 'anonymise',
            fieldPaths: ['metadata', 'return_to', 'last_error_code'],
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

        $payment = $this->findPayment($item->recordId, $item->tenantId);
        if ($payment === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'anonymised');
        }

        $this->anonymise($payment, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $payment->id, 'anonymised');
    }

    private function findPayment(string $id, ?string $tenantId): ?FormPayment
    {
        if (! Schema::hasTable(FormPayment::configuredTable())) {
            return null;
        }

        return FormPayment::query()
            ->forTenant($tenantId)
            ->whereKey($id)
            ->first();
    }

    private function requirePayment(Model $record): FormPayment
    {
        if (! $record instanceof FormPayment) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormPayment::class.'.');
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
