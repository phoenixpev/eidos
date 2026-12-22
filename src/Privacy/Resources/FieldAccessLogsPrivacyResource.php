<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\ErasureOutcome;
use Eidos\Forms\Privacy\Dsr\ErasurePlanItem;
use Eidos\Forms\Privacy\Dsr\PrivacyRecordRef;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\Models\FormFieldAccessLog;
use Eidos\Forms\Privacy\Models\FormLegalHold;
use Eidos\Forms\Privacy\Models\FormSubjectIndex;
use Eidos\Forms\Privacy\PrivacyMaintenance;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\LegalHoldScope;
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
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

final class FieldAccessLogsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_field_access_logs';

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
        $days = 365;
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.privacy.access_log.retention_days', 365);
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
     * @return Builder<FormFieldAccessLog>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormFieldAccessLog> $query */
        $query = FormFieldAccessLog::query();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->whereNotNull('reason');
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
        $log = $this->requireAccessLog($record);

        PrivacyMaintenance::run(function () use ($log): void {
            DB::transaction(function () use ($log): void {
                $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                    self::RESOURCE_NAME,
                    $log->id,
                    $log->tenant_id,
                );
                $log->delete();
            });
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $log = $this->requireAccessLog($record);

        PrivacyMaintenance::run(function () use ($log): void {
            DB::transaction(function () use ($log): void {
                $log->reason = null;
                $log->save();

                $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                    self::RESOURCE_NAME,
                    $log->id,
                    $log->tenant_id,
                );
            });
        });
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void
    {
        if (! in_array('reason', $paths, true)) {
            return;
        }

        $this->anonymise($record, AnonymisationPlan::make($anonymiser));
    }

    public function legalHoldKey(Model $record): LegalHoldSubjectRef
    {
        $log = $this->requireAccessLog($record);
        $normalizedTenant = TenantContext::normalize($log->tenant_id);
        $hashes = [];
        if (
            $log->subject_type !== null
            && $log->subject_type !== FormSubmission::class
            && $log->subject_id !== null
            && trim($log->subject_id) !== ''
        ) {
            $hashes[] = [
                'type' => SubjectIdentifierType::UserId->value,
                'hash' => $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $log->subject_id),
            ];
        }
        $hashes = $this->mergeIndexHashes($hashes, $normalizedTenant, $log->id);

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: $log->form_key,
            submissionId: $log->submission_id,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $log->id,
        );
    }

    /**
     * @return LazyCollection<int, PrivacyRecordRef>
     */
    public function locate(SubjectIdentity $subject, SubjectIndex $index): LazyCollection
    {
        $hashes = $this->resolveNormalizer()->hashesForIdentity($subject);
        $normalizedTenant = TenantContext::normalize($subject->tenantId());
        $userType = $subject->userType();
        $userId = $subject->userId();

        /** @var array<string, array{role: 'subject'|'mention', fieldPaths: list<string>, matchedBy: string}> $matches */
        $matches = [];

        foreach ($index->groupedByRecord(self::RESOURCE_NAME, $hashes, $normalizedTenant) as $entry) {
            $matches[$entry['recordId']] = [
                'role' => $entry['role'],
                'fieldPaths' => $entry['fieldPaths'],
                'matchedBy' => 'index',
            ];
        }

        // Match strictly on subject_type/subject_id (never viewer_type/viewer_id).
        if ($userType !== null && $userId !== null) {
            $directQuery = FormFieldAccessLog::query()
                ->where('subject_type', $userType)
                ->where('subject_id', $userId);

            if ($normalizedTenant !== null) {
                $directQuery->forTenant($normalizedTenant);
            } else {
                $directQuery->whereNull('tenant_id');
            }

            foreach ($directQuery->get(['id']) as $row) {
                if (! isset($matches[$row->id])) {
                    $matches[$row->id] = [
                        'role' => 'subject',
                        'fieldPaths' => ['reason'],
                        'matchedBy' => 'subject_ref',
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
                $query = FormFieldAccessLog::query()->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $query->forTenant($normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $log) {
                    $match = $matches[$log->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $log->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'] !== [] ? $match['fieldPaths'] : ['reason'],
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
        $log = $this->findAccessLog($ref->recordId, $ref->tenantId);
        if ($log === null) {
            return;
        }

        // Exclude ip_hash and internal viewer details from subject export.
        $writer->addJson("access_logs/{$log->id}.json", [
            'id' => $log->id,
            'form_key' => $log->form_key,
            'submission_id' => $log->submission_id,
            'field_path' => $log->field_path,
            'pii_categories' => $log->pii_categories,
            'action' => $log->action,
            'record_count' => $log->record_count,
            'created_at' => $log->created_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        // Keep security audit rows of viewers; only clear encrypted reason text.
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'anonymise',
            fieldPaths: ['reason'],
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

        $log = $this->findAccessLog($item->recordId, $item->tenantId);
        if ($log === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'anonymised');
        }

        $this->anonymise($log, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $log->id, 'anonymised');
    }

    private function findAccessLog(string $id, ?string $tenantId): ?FormFieldAccessLog
    {
        $query = FormFieldAccessLog::query()->whereKey($id);
        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        return $query->first();
    }

    private function requireAccessLog(Model $record): FormFieldAccessLog
    {
        if (! $record instanceof FormFieldAccessLog) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormFieldAccessLog::class.'.');
        }

        return $record;
    }

    /**
     * @param  list<array{type: string, hash: string}>  $hashes
     * @return list<array{type: string, hash: string}>
     */
    private function mergeIndexHashes(array $hashes, ?string $normalizedTenant, ?string $recordId): array
    {
        if ($hashes === [] || $recordId === null) {
            return $hashes;
        }

        // LegalHoldService skips form_subject_index when subjectHashes is non-empty, so union index rows if a subject hold is active.
        $holdQuery = FormLegalHold::query()
            ->active()
            ->where('scope_type', LegalHoldScope::TYPE_SUBJECT);
        if ($normalizedTenant !== null) {
            $holdQuery->where('tenant_id', $normalizedTenant);
        } else {
            $holdQuery->whereNull('tenant_id');
        }

        if (! $holdQuery->exists()) {
            return $hashes;
        }

        $seen = [];
        foreach ($hashes as $entry) {
            $seen[$entry['type'].'|'.$entry['hash']] = true;
        }

        $indexRows = FormSubjectIndex::query()
            ->where('resource', self::RESOURCE_NAME)
            ->where('record_id', $recordId)
            ->when(
                $normalizedTenant !== null,
                static fn ($q) => $q->where('tenant_id', $normalizedTenant),
                static fn ($q) => $q->whereNull('tenant_id'),
            )
            ->get(['identifier_type', 'identifier_hash']);

        foreach ($indexRows as $row) {
            $key = $row->identifier_type.'|'.$row->identifier_hash;
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $hashes[] = ['type' => $row->identifier_type, 'hash' => $row->identifier_hash];
            }
        }

        return $hashes;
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
