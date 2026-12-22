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

final class WebhookDeliveriesPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_webhook_deliveries';

    private const ANONYMISED_BODY_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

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
     * @return Builder<FormWebhookDelivery>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormWebhookDelivery> $query */
        $query = FormWebhookDelivery::query();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where(static function (Builder $scope): void {
                $scope->whereNotNull('request_body')
                    ->orWhereNotNull('request_headers')
                    ->orWhereNotNull('last_error_message');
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
        $delivery = $this->requireDelivery($record);
        $indexer = $this->resolvePrivacyManager()->indexer();

        DB::transaction(function () use ($delivery, $indexer): void {
            if (Schema::hasTable(FormWebhookDeliveryAttempt::configuredTable())) {
                $attemptIds = FormWebhookDeliveryAttempt::query()
                    ->forTenant($delivery->tenant_id)
                    ->where('delivery_id', $delivery->id)
                    ->pluck('id');
                foreach ($attemptIds as $attemptId) {
                    if (is_string($attemptId) && $attemptId !== '') {
                        $indexer->deleteForRecord(
                            WebhookDeliveryAttemptsPrivacyResource::RESOURCE_NAME,
                            $attemptId,
                            $delivery->tenant_id,
                        );
                    }
                }

                // Explicitly remove child attempts for databases/connections without FK cascades (e.g. SQLite).
                FormWebhookDeliveryAttempt::query()
                    ->forTenant($delivery->tenant_id)
                    ->where('delivery_id', $delivery->id)
                    ->delete();
            }

            $indexer->deleteForRecord(
                self::RESOURCE_NAME,
                $delivery->id,
                $delivery->tenant_id,
            );
            $delivery->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $delivery = $this->requireDelivery($record);

        DB::transaction(function () use ($delivery): void {
            $delivery->request_body = null;
            $delivery->request_headers = null;
            $delivery->request_body_sha256 = self::ANONYMISED_BODY_HASH;
            $delivery->payload_bytes = 0;
            $delivery->last_error_message = null;
            $delivery->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $delivery->id,
                $delivery->tenant_id,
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
        $delivery = $this->requireDelivery($record);

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($delivery->tenant_id),
            formKey: $delivery->form_key,
            submissionId: $delivery->submission_id,
            subjectHashes: [],
            resource: self::RESOURCE_NAME,
            recordId: $delivery->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormWebhookDelivery::configuredTable())) {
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

        $submissionIds = $this->locateSubmissionIds($subject, $index, $hashes, $normalizedTenant);
        if ($submissionIds !== []) {
            foreach (array_chunk($submissionIds, 500) as $submissionChunk) {
                $query = FormWebhookDelivery::query()
                    ->forTenant($normalizedTenant)
                    ->whereIn('submission_id', $submissionChunk);

                foreach ($query->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['request_body', 'request_headers', 'last_error_message'],
                            'matchedBy' => 'submission_id',
                        ];
                    } else {
                        $matches[$row->id]['role'] = 'subject';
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
                $query = FormWebhookDelivery::query()
                    ->forTenant($normalizedTenant)
                    ->whereIn('id', $idChunk);

                foreach ($query->lazyById(200) as $delivery) {
                    $match = $matches[$delivery->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $delivery->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'] !== [] ? $match['fieldPaths'] : ['request_body'],
                        tenantId: $delivery->tenant_id,
                        formKey: $delivery->form_key,
                        submissionId: $delivery->submission_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $delivery = $this->findDelivery($ref->recordId, $ref->tenantId);
        if ($delivery === null) {
            return;
        }

        // Exclude scope_hash, request_body, raw URLs, and header values.
        $writer->addJson("webhook_deliveries/{$delivery->id}.json", [
            'id' => $delivery->id,
            'endpoint_key' => $delivery->endpoint_key,
            'driver' => $delivery->driver,
            'form_key' => $delivery->form_key,
            'submission_id' => $delivery->submission_id,
            'submission_reference' => $delivery->submission_reference,
            'event' => $delivery->event,
            'status' => $delivery->status->value,
            'attempt_count' => $delivery->attempt_count,
            'last_http_status' => $delivery->last_http_status,
            'completed_at' => $delivery->completed_at?->toIso8601String(),
            'created_at' => $delivery->created_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'anonymise',
            fieldPaths: ['request_body', 'request_headers', 'last_error_message'],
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

        $delivery = $this->findDelivery($item->recordId, $item->tenantId);
        if ($delivery === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, $item->action === 'delete' ? 'deleted' : 'anonymised');
        }

        if ($item->action === 'delete') {
            $this->delete($delivery);

            return new ErasureOutcome(self::RESOURCE_NAME, $delivery->id, 'deleted');
        }

        $this->anonymise($delivery, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $delivery->id, 'anonymised');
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

    private function findDelivery(string $id, ?string $tenantId): ?FormWebhookDelivery
    {
        if (! Schema::hasTable(FormWebhookDelivery::configuredTable())) {
            return null;
        }

        return FormWebhookDelivery::query()
            ->forTenant($tenantId)
            ->whereKey($id)
            ->first();
    }

    private function requireDelivery(Model $record): FormWebhookDelivery
    {
        if (! $record instanceof FormWebhookDelivery) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormWebhookDelivery::class.'.');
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
