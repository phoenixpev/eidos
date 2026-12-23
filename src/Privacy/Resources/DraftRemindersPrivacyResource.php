<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormDraftReminder;
use Eidos\Forms\Notifications\SuppressionList;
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

final class DraftRemindersPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const string RESOURCE_NAME = 'form_draft_reminders';

    private const string ANONYMISED_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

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
        $days = 90;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.reminders.retention_days', 90);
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
     * @return Builder<FormDraftReminder>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormDraftReminder> $query */
        $query = FormDraftReminder::query()->withoutTenantScope();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where('recipient_hash', '!=', self::ANONYMISED_HASH);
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
        $reminder = $this->requireReminder($record);

        DB::transaction(function () use ($reminder): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $reminder->id,
                $reminder->tenant_id,
            );
            $reminder->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $reminder = $this->requireReminder($record);

        DB::transaction(function () use ($reminder): void {
            $reminder->recipient_hash = self::ANONYMISED_HASH;
            $reminder->guest_resume_id = null;
            $reminder->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $reminder->id,
                $reminder->tenant_id,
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
        $reminder = $this->requireReminder($record);

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($reminder->tenant_id),
            formKey: $reminder->form_key,
            submissionId: null,
            subjectHashes: [],
            resource: self::RESOURCE_NAME,
            recordId: $reminder->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormDraftReminder::configuredTable())) {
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

        $recipientHashes = [];
        foreach ($subject->identifiers() as $entry) {
            if ($entry['type'] === SubjectIdentifierType::Email->value) {
                $recipientHashes[] = SuppressionList::hashEmail($entry['value']);
            }
        }
        $recipientHashes = array_values(array_unique($recipientHashes));

        if ($recipientHashes !== []) {
            foreach (array_chunk($recipientHashes, 500) as $chunk) {
                $query = FormDraftReminder::query()
                    ->withoutTenantScope()
                    ->whereIn('recipient_hash', $chunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['recipient_hash'],
                            'matchedBy' => 'recipient_hash',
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
                $query = FormDraftReminder::query()
                    ->withoutTenantScope()
                    ->whereIn('id', $idChunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->lazyById(200) as $reminder) {
                    $match = $matches[$reminder->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $reminder->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $reminder->tenant_id,
                        formKey: $reminder->form_key,
                        submissionId: null,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $reminder = $this->findReminder($ref->recordId, $ref->tenantId);
        if ($reminder === null) {
            return;
        }

        $writer->addJson("draft_reminders/{$reminder->id}.json", [
            'id' => $reminder->id,
            'form_key' => $reminder->form_key,
            'draft_id' => $reminder->draft_id,
            'sequence' => $reminder->sequence,
            'status' => $reminder->status,
            'skip_reason' => $reminder->skip_reason,
            'due_at' => $reminder->due_at->toIso8601String(),
            'sent_at' => $reminder->sent_at?->toIso8601String(),
            'created_at' => $reminder->created_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'delete',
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

        $reminder = $this->findReminder($item->recordId, $item->tenantId);
        if ($reminder === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, $item->action === 'anonymise' ? 'anonymised' : 'deleted');
        }

        if ($item->action === 'anonymise') {
            $this->anonymise($reminder, AnonymisationPlan::make(Anonymiser::null()));

            return new ErasureOutcome(self::RESOURCE_NAME, $reminder->id, 'anonymised');
        }

        $this->delete($reminder);

        return new ErasureOutcome(self::RESOURCE_NAME, $reminder->id, 'deleted');
    }

    /**
     * @param  Builder<FormDraftReminder>  $query
     */
    private function applyTenantFilter(Builder $query, ?string $normalizedTenant): void
    {
        $normalizedTenant !== null
            ? $query->where('tenant_id', $normalizedTenant)
            : $query->whereNull('tenant_id');
    }

    private function findReminder(string $id, ?string $tenantId): ?FormDraftReminder
    {
        if (! Schema::hasTable(FormDraftReminder::configuredTable())) {
            return null;
        }

        return FormDraftReminder::query()
            ->forTenant($tenantId)
            ->whereKey($id)
            ->first();
    }

    private function requireReminder(Model $record): FormDraftReminder
    {
        if (! $record instanceof FormDraftReminder) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormDraftReminder::class.'.');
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
