<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Eidos\Forms\Notifications\NotificationDispatcher;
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
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

final class NotificationLogsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_notification_logs';

    private const ANONYMISED_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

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
        $days = 90;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.notifications.log_retention_days', 90);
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
     * @return Builder<FormNotificationLog>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormNotificationLog> $query */
        $query = FormNotificationLog::query()->withoutTenantScope();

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
                $scope->where('recipient_display', '!=', Redactor::MASK)
                    ->orWhere('recipient_hash', '!=', self::ANONYMISED_HASH)
                    ->orWhereNotNull('error');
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
        $log = $this->requireNotificationLog($record);

        DB::transaction(function () use ($log): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $log->id,
                $log->tenant_id,
            );
            $log->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $log = $this->requireNotificationLog($record);

        DB::transaction(function () use ($log): void {
            $log->recipient_display = Redactor::MASK;
            $log->recipient_hash = self::ANONYMISED_HASH;
            $log->error = null;
            $log->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $log->id,
                $log->tenant_id,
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
        $log = $this->requireNotificationLog($record);

        return new LegalHoldSubjectRef(
            tenantId: TenantContext::normalize($log->tenant_id),
            formKey: $log->form_key,
            submissionId: $log->submission_id,
            subjectHashes: [],
            resource: self::RESOURCE_NAME,
            recordId: $log->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        if (! Schema::hasTable(FormNotificationLog::configuredTable())) {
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

        $recipientHashes = $this->buildRecipientHashes($subject);
        if ($recipientHashes !== []) {
            foreach (array_chunk($recipientHashes, 500) as $hashChunk) {
                $query = FormNotificationLog::query()
                    ->withoutTenantScope()
                    ->whereIn('recipient_hash', $hashChunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['recipient_display', 'error'],
                            'matchedBy' => 'recipient_hash',
                        ];
                    } else {
                        $matches[$row->id]['role'] = 'subject';
                    }
                }
            }
        }

        $submissionIds = $this->locateSubmissionIds($subject, $index, $hashes, $normalizedTenant);
        if ($submissionIds !== []) {
            foreach (array_chunk($submissionIds, 500) as $submissionChunk) {
                $query = FormNotificationLog::query()
                    ->withoutTenantScope()
                    ->whereIn('submission_id', $submissionChunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->get(['id']) as $row) {
                    if (! isset($matches[$row->id])) {
                        $matches[$row->id] = [
                            'role' => 'subject',
                            'fieldPaths' => ['recipient_display', 'error'],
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
                $query = FormNotificationLog::query()
                    ->withoutTenantScope()
                    ->whereIn('id', $idChunk);
                $this->applyTenantFilter($query, $normalizedTenant);

                foreach ($query->lazyById(200) as $log) {
                    $match = $matches[$log->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $log->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'] !== [] ? $match['fieldPaths'] : ['recipient_display', 'error'],
                        tenantId: $log->tenant_id,
                        formKey: $log->form_key,
                        submissionId: $log->submission_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $log = $this->findNotificationLog($ref->recordId, $ref->tenantId);
        if ($log === null) {
            return;
        }

        // Exclude recipient_hash, dedupe_key, and internal error diagnostics.
        $writer->addJson("notification_logs/{$log->id}.json", [
            'id' => $log->id,
            'form_key' => $log->form_key,
            'submission_id' => $log->submission_id,
            'rule_key' => $log->rule_key,
            'trigger' => $log->trigger,
            'channel' => $log->channel,
            'recipient_display' => $log->recipient_display,
            'category' => $log->category,
            'status' => $log->status,
            'skip_reason' => $log->skip_reason,
            'attempts' => $log->attempts,
            'sent_at' => $log->sent_at?->toIso8601String(),
            'created_at' => $log->created_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'anonymise',
            fieldPaths: ['recipient_display', 'error'],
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

        $log = $this->findNotificationLog($item->recordId, $item->tenantId);
        if ($log === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, $item->action === 'delete' ? 'deleted' : 'anonymised');
        }

        if ($item->action === 'delete') {
            $this->delete($log);

            return new ErasureOutcome(self::RESOURCE_NAME, $log->id, 'deleted');
        }

        $this->anonymise($log, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $log->id, 'anonymised');
    }

    /**
     * Match `SuppressionList::hashEmail()` (`email:`) via `NotificationDispatcher::hashRecipient('mail', ...)`
     * and user-scoped channel hashes (`channel:userType:userId`).
     *
     * @return list<string>
     */
    private function buildRecipientHashes(SubjectIdentity $subject): array
    {
        $seen = [];
        $hashes = [];

        foreach ($subject->identifiers() as $entry) {
            if ($entry['type'] !== SubjectIdentifierType::Email->value) {
                continue;
            }

            $hash = SuppressionList::hashEmail($entry['value']);
            if (! isset($seen[$hash])) {
                $seen[$hash] = true;
                $hashes[] = $hash;
            }
        }

        $userType = $subject->userType();
        $userId = $subject->userId();
        if ($userType !== null && $userId !== null) {
            foreach (['database', 'slack', 'slack_webhook', 'teams'] as $channel) {
                $hash = NotificationDispatcher::hashRecipient($channel, $userType.':'.$userId);
                if (! isset($seen[$hash])) {
                    $seen[$hash] = true;
                    $hashes[] = $hash;
                }
            }
        }

        return $hashes;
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

    /**
     * @param  Builder<FormNotificationLog>  $query
     */
    private function applyTenantFilter(Builder $query, ?string $normalizedTenant): void
    {
        if ($normalizedTenant !== null) {
            $query->where('tenant_id', $normalizedTenant);
        } else {
            $query->whereNull('tenant_id');
        }
    }

    private function findNotificationLog(string $id, ?string $tenantId): ?FormNotificationLog
    {
        if (! Schema::hasTable(FormNotificationLog::configuredTable())) {
            return null;
        }

        $query = FormNotificationLog::query()
            ->withoutTenantScope()
            ->whereKey($id);

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        } else {
            $query->whereNull('tenant_id');
        }

        return $query->first();
    }

    private function requireNotificationLog(Model $record): FormNotificationLog
    {
        if (! $record instanceof FormNotificationLog) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormNotificationLog::class.'.');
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
