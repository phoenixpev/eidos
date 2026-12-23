<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Destinations\Models\FormWebhookDeliveryAttempt;
use Eidos\Forms\Models\FormSubmission;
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
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

final class WebhookDeliveryAttemptsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_webhook_delivery_attempts';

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

    public function defaultPolicy(): RetentionPolicy
    {
        $days = 30;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.integrations.log.retention_days', 30);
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
     * @return Builder<FormWebhookDeliveryAttempt>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormWebhookDeliveryAttempt> $query */
        $query = FormWebhookDeliveryAttempt::query();

        if (Schema::hasTable(FormWebhookDelivery::configuredTable())) {
            $query->with('delivery:id,form_key,submission_id');
        }

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where(static function (Builder $scope): void {
                $scope->whereNotNull('response_excerpt')
                    ->orWhereNotNull('response_headers')
                    ->orWhereNotNull('error_message');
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

        DB::transaction(function () use ($attempt): void {
            $attempt->response_excerpt = null;
            $attempt->response_headers = null;
            $attempt->error_message = null;
            $attempt->save();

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
        $formKey = null;
        $submissionId = null;

        $delivery = $attempt->relationLoaded('delivery')
            ? $attempt->delivery
            : (Schema::hasTable(FormWebhookDelivery::configuredTable())
                ? FormWebhookDelivery::query()->forTenant($attempt->tenant_id)->whereKey($attempt->delivery_id)->first(['form_key', 'submission_id'])
                : null);

        if ($delivery instanceof FormWebhookDelivery) {
            $formKey = $delivery->form_key;
            $submissionId = $delivery->submission_id;
        }

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($attempt->tenant_id),
            formKey: $formKey,
            submissionId: $submissionId,
            subjectHashes: [],
            resource: self::RESOURCE_NAME,
            recordId: $attempt->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormWebhookDeliveryAttempt::configuredTable())) {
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

        /** @var array<string, array{formKey: string, submissionId: string|null}> $deliveryMeta */
        $deliveryMeta = [];

        if (Schema::hasTable(FormWebhookDelivery::configuredTable())) {
            $submissionIds = $this->locateSubmissionIds($subject, $index, $hashes, $normalizedTenant);
            if ($submissionIds !== []) {
                foreach (array_chunk($submissionIds, 500) as $submissionChunk) {
                    $deliveries = FormWebhookDelivery::query()
                        ->forTenant($normalizedTenant)
                        ->whereIn('submission_id', $submissionChunk)
                        ->get(['id', 'form_key', 'submission_id']);

                    $deliveryIds = [];
                    foreach ($deliveries as $delivery) {
                        $deliveryMeta[$delivery->id] = [
                            'formKey' => $delivery->form_key,
                            'submissionId' => $delivery->submission_id,
                        ];
                        $deliveryIds[] = $delivery->id;
                    }

                    if ($deliveryIds === []) {
                        continue;
                    }

                    foreach (array_chunk($deliveryIds, 500) as $deliveryChunk) {
                        $attemptIds = FormWebhookDeliveryAttempt::query()
                            ->forTenant($normalizedTenant)
                            ->whereIn('delivery_id', $deliveryChunk)
                            ->pluck('id');

                        foreach ($attemptIds as $attemptId) {
                            if (! is_string($attemptId) || $attemptId === '') {
                                continue;
                            }

                            if (! isset($matches[$attemptId])) {
                                $matches[$attemptId] = [
                                    'role' => 'subject',
                                    'fieldPaths' => ['response_excerpt', 'response_headers', 'error_message'],
                                    'matchedBy' => 'submission_id',
                                ];
                            } else {
                                $matches[$attemptId]['role'] = 'subject';
                            }
                        }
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

        return LazyCollection::make(function () use ($ids, $matches, $deliveryMeta, $normalizedTenant) {
            foreach (array_chunk($ids, 500) as $idChunk) {
                $attempts = FormWebhookDeliveryAttempt::query()
                    ->forTenant($normalizedTenant)
                    ->whereIn('id', $idChunk)
                    ->orderBy('id')
                    ->get();

                $missingDeliveryIds = [];
                foreach ($attempts as $attempt) {
                    if (! isset($deliveryMeta[$attempt->delivery_id])) {
                        $missingDeliveryIds[] = $attempt->delivery_id;
                    }
                }
                $missingDeliveryIds = array_values(array_unique($missingDeliveryIds));

                if ($missingDeliveryIds !== [] && Schema::hasTable(FormWebhookDelivery::configuredTable())) {
                    foreach (array_chunk($missingDeliveryIds, 500) as $deliveryChunk) {
                        $parents = FormWebhookDelivery::query()
                            ->forTenant($normalizedTenant)
                            ->whereIn('id', $deliveryChunk)
                            ->get(['id', 'form_key', 'submission_id']);

                        foreach ($parents as $parent) {
                            $deliveryMeta[$parent->id] = [
                                'formKey' => $parent->form_key,
                                'submissionId' => $parent->submission_id,
                            ];
                        }
                    }
                }

                foreach ($attempts as $attempt) {
                    $match = $matches[$attempt->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    $meta = $deliveryMeta[$attempt->delivery_id] ?? null;

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $attempt->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'] !== [] ? $match['fieldPaths'] : ['response_excerpt'],
                        tenantId: $attempt->tenant_id,
                        formKey: $meta['formKey'] ?? null,
                        submissionId: $meta['submissionId'] ?? null,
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

        // Exclude response_excerpt, response_headers, and raw error details.
        $writer->addJson("webhook_delivery_attempts/{$attempt->id}.json", [
            'id' => $attempt->id,
            'delivery_id' => $attempt->delivery_id,
            'attempt_number' => $attempt->attempt_number,
            'started_at' => $attempt->started_at->toIso8601String(),
            'duration_ms' => $attempt->duration_ms,
            'outcome' => $attempt->outcome->value,
            'http_status' => $attempt->http_status,
            'error_code' => $attempt->error_code,
            'retry_after_seconds' => $attempt->retry_after_seconds,
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'anonymise',
            fieldPaths: ['response_excerpt', 'response_headers', 'error_message'],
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
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, $item->action === 'delete' ? 'deleted' : 'anonymised');
        }

        if ($item->action === 'delete') {
            $this->delete($attempt);

            return new ErasureOutcome(self::RESOURCE_NAME, $attempt->id, 'deleted');
        }

        $this->anonymise($attempt, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $attempt->id, 'anonymised');
    }

    /**
     * @param  list<array{type: string, hash: string}>  $hashes
     * @return list<string>
     */
    private function locateSubmissionIds(
        SubjectIdentity $subject,
        SubjectIndex $index,
        array $hashes,
        ?string $normalizedTenant,
    ): array {
        $seen = [];

        foreach ($index->groupedByRecord(SubmissionsPrivacyResource::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            if ($entry['role'] === 'subject' && $entry['recordId'] !== '') {
                $seen[$entry['recordId']] = true;
            }
        }

        $table = (new FormSubmission)->getTable();
        if (! Schema::hasTable($table)) {
            $ids = array_keys($seen);
            sort($ids);

            return $ids;
        }

        $userType = $subject->userType();
        $userId = $subject->userId();
        $guestEmailHashes = [];
        foreach ($subject->identifiers() as $entry) {
            if ($entry['type'] === SubjectIdentifierType::Email->value) {
                $guestEmailHashes[] = GuestResumeService::hashEmail($entry['value']);
            }
        }
        $guestEmailHashes = array_values(array_unique($guestEmailHashes));

        if (($userType !== null && $userId !== null) || $guestEmailHashes !== []) {
            $query = DB::table($table);
            if ($normalizedTenant !== null) {
                $query->where('tenant_id', $normalizedTenant);
            } else {
                $query->whereNull('tenant_id');
            }

            $query->where(static function ($nested) use ($userType, $userId, $guestEmailHashes): void {
                if ($userType !== null && $userId !== null) {
                    $nested->orWhere(static function ($submitter) use ($userType, $userId): void {
                        $submitter->where('submitter_type', $userType)
                            ->where('submitter_id', $userId);
                    })->orWhere(static function ($subj) use ($userType, $userId): void {
                        $subj->where('subject_type', $userType)
                            ->where('subject_id', $userId);
                    });
                }

                if ($guestEmailHashes !== []) {
                    $nested->orWhereIn('guest_email_hash', $guestEmailHashes);
                }
            });

            foreach ($query->pluck('id') as $subId) {
                if (is_string($subId) && $subId !== '') {
                    $seen[$subId] = true;
                }
            }
        }

        $ids = array_keys($seen);
        sort($ids);

        return $ids;
    }

    private function findAttempt(string $id, ?string $tenantId): ?FormWebhookDeliveryAttempt
    {
        if (! Schema::hasTable(FormWebhookDeliveryAttempt::configuredTable())) {
            return null;
        }

        return FormWebhookDeliveryAttempt::query()
            ->forTenant($tenantId)
            ->whereKey($id)
            ->first();
    }

    private function requireAttempt(Model $record): FormWebhookDeliveryAttempt
    {
        if (! $record instanceof FormWebhookDeliveryAttempt) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormWebhookDeliveryAttempt::class.'.');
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
