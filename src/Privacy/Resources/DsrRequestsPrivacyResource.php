<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Resources;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\DsrStatus;
use Eidos\Forms\Privacy\Dsr\ErasureOutcome;
use Eidos\Forms\Privacy\Dsr\ErasurePlanItem;
use Eidos\Forms\Privacy\Dsr\PrivacyRecordRef;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\Models\FormDsrRequest;
use Eidos\Forms\Privacy\Models\FormLegalHold;
use Eidos\Forms\Privacy\Models\FormSubjectIndex;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class DsrRequestsPrivacyResource implements RetainableResourceContract, SubjectDataResourceContract
{
    public const RESOURCE_NAME = 'form_dsr_requests';

    /** @var list<string> */
    private const ENCRYPTED_CLEARABLE_FIELDS = [
        'subject_identifiers',
        'verification_note',
        'dry_run_report',
        'rejection_reason',
    ];

    /** @var list<string> */
    private const TERMINAL_STATUSES = [
        DsrStatus::Completed->value,
        DsrStatus::Rejected->value,
        DsrStatus::Cancelled->value,
    ];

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
            $raw = $container->make('config')->get('form-builder.privacy.dsr.clear_identifiers_after_days', 30);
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
     * @return Builder<FormDsrRequest>
     */
    public function candidates(RetentionPolicy $policy, CarbonImmutable $cutoff, ?string $tenantId): Builder
    {
        /** @var Builder<FormDsrRequest> $query */
        $query = FormDsrRequest::query();

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        $query->whereIn('status', self::TERMINAL_STATUSES);

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
            $query->where(static function (Builder $nested): void {
                $nested->whereNotNull('subject_identifiers')
                    ->orWhereNotNull('verification_note')
                    ->orWhereNotNull('dry_run_report')
                    ->orWhereNotNull('rejection_reason');
            });
        }

        $query->where(static function (Builder $scope) use ($cutoff): void {
            $scope->where('completed_at', '<=', $cutoff)
                ->orWhere(static function (Builder $fallback) use ($cutoff): void {
                    $fallback->whereNull('completed_at')
                        ->where('updated_at', '<=', $cutoff);
                });
        });

        return $query;
    }

    /**
     * @return iterable<StoredFileRef>
     */
    public function files(Model $record): iterable
    {
        if (! $record instanceof FormDsrRequest) {
            return [];
        }

        if ($record->export_path === null || trim($record->export_path) === '' || str_contains($record->export_path, "\0")) {
            return [];
        }

        return [
            new StoredFileRef(
                disk: $this->exportDisk(),
                path: trim($record->export_path),
                fieldPath: 'export_path',
            ),
        ];
    }

    public function delete(Model $record): void
    {
        $request = $this->requireDsrRequest($record);

        $fileResult = $this->deleteFiles($this->files($request));
        if ($fileResult['errors'] > 0) {
            $this->logFileDeleteFailure($request->id, $fileResult['errors']);

            throw new RuntimeException("Failed to delete {$fileResult['errors']} export file(s) for DSR request [{$request->id}].");
        }

        DB::transaction(function () use ($request): void {
            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $request->id,
                $request->tenant_id,
            );
            $request->delete();
        });
    }

    public function anonymise(Model $record, AnonymisationPlan $plan): void
    {
        $request = $this->requireDsrRequest($record);

        // Preserve subject_hashes, dry_run_hash, status, and result as audit proof;
        // clear encrypted identifiers, verification notes, dry-run reports, and rejection reasons.
        DB::transaction(function () use ($request): void {
            $request->forceFill([
                'subject_identifiers' => null,
                'verification_note' => null,
                'dry_run_report' => null,
                'rejection_reason' => null,
            ])->save();

            $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                self::RESOURCE_NAME,
                $request->id,
                $request->tenant_id,
            );
        });
    }

    /**
     * @param  list<string>  $paths
     */
    public function purgeFields(Model $record, array $paths, Anonymiser $anonymiser): void
    {
        $request = $this->requireDsrRequest($record);
        $updates = [];

        foreach (self::ENCRYPTED_CLEARABLE_FIELDS as $field) {
            if (in_array($field, $paths, true)) {
                $updates[$field] = null;
            }
        }

        if ($updates === []) {
            return;
        }

        DB::transaction(function () use ($request, $updates, $paths): void {
            $request->forceFill($updates)->save();
            $this->resolvePrivacyManager()->indexer()->deleteForFields(
                self::RESOURCE_NAME,
                $request->id,
                $paths,
                $request->tenant_id,
            );
        });
    }

    public function legalHoldKey(Model $record): LegalHoldSubjectRef
    {
        $request = $this->requireDsrRequest($record);
        $normalizedTenant = TenantContext::normalize($request->tenant_id);
        $seen = [];
        $hashes = [];

        foreach ($request->subject_hashes as $entry) {
            $type = strtolower(trim($entry['type']));
            $hash = $entry['hash'];
            if ($type === '' || $hash === '') {
                continue;
            }
            $key = $type.'|'.$hash;
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $hashes[] = ['type' => $type, 'hash' => $hash];
            }
        }

        if ($request->subject_user_id !== null && trim($request->subject_user_id) !== '') {
            $userHash = $this->resolveNormalizer()->hash(SubjectIdentifierType::UserId->value, $request->subject_user_id);
            $key = SubjectIdentifierType::UserId->value.'|'.$userHash;
            if (! isset($seen[$key])) {
                $hashes[] = ['type' => SubjectIdentifierType::UserId->value, 'hash' => $userHash];
            }
        }

        $hashes = $this->mergeIndexHashes($hashes, $normalizedTenant, $request->id);

        return new LegalHoldSubjectRef(
            tenantId: $normalizedTenant,
            formKey: null,
            submissionId: null,
            subjectHashes: $hashes,
            resource: self::RESOURCE_NAME,
            recordId: $request->id,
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

        if ($userType !== null && $userId !== null) {
            $userQuery = FormDsrRequest::query()
                ->where('subject_user_type', $userType)
                ->where('subject_user_id', $userId);
            if ($normalizedTenant !== null) {
                $userQuery->forTenant($normalizedTenant);
            } else {
                $userQuery->whereNull('tenant_id');
            }

            foreach ($userQuery->get(['id']) as $row) {
                $matches[$row->id] = [
                    'role' => 'subject',
                    'fieldPaths' => self::ENCRYPTED_CLEARABLE_FIELDS,
                    'matchedBy' => 'subject_user',
                ];
            }
        }

        $hashLookup = [];
        foreach ($hashes as $entry) {
            $hashLookup[$entry['type'].'|'.$entry['hash']] = true;
        }

        if ($hashLookup !== []) {
            $scanQuery = FormDsrRequest::query()
                ->select(['id', 'subject_user_type', 'subject_user_id', 'subject_hashes']);
            if ($normalizedTenant !== null) {
                $scanQuery->forTenant($normalizedTenant);
            } else {
                $scanQuery->whereNull('tenant_id');
            }

            foreach ($scanQuery->lazyById(200) as $row) {
                if (isset($matches[$row->id]) && $matches[$row->id]['matchedBy'] === 'subject_user') {
                    continue;
                }

                $matchedByUser = $userType !== null
                    && $userId !== null
                    && $row->subject_user_type === $userType
                    && $row->subject_user_id === $userId;

                $matchedByHash = false;
                if (! $matchedByUser) {
                    foreach ($row->subject_hashes as $entry) {
                        $type = $entry['type'];
                        $hash = $entry['hash'];
                        if (isset($hashLookup[$type.'|'.$hash])) {
                            $matchedByHash = true;
                            break;
                        }
                    }
                }

                if ($matchedByUser || $matchedByHash) {
                    $matches[$row->id] = [
                        'role' => 'subject',
                        'fieldPaths' => self::ENCRYPTED_CLEARABLE_FIELDS,
                        'matchedBy' => $matchedByUser ? 'subject_user' : 'subject_hashes',
                    ];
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
                $query = FormDsrRequest::query()
                    ->select(['id', 'tenant_id'])
                    ->whereIn('id', $idChunk);
                if ($normalizedTenant !== null) {
                    $query->forTenant($normalizedTenant);
                } else {
                    $query->whereNull('tenant_id');
                }

                foreach ($query->lazyById(200) as $request) {
                    $match = $matches[$request->id] ?? null;
                    if ($match === null) {
                        continue;
                    }

                    yield new PrivacyRecordRef(
                        resource: self::RESOURCE_NAME,
                        recordId: $request->id,
                        role: $match['role'],
                        matchedFieldPaths: $match['fieldPaths'],
                        tenantId: $request->tenant_id,
                        matchedBy: $match['matchedBy'],
                    );
                }
            }
        });
    }

    public function export(PrivacyRecordRef $ref, DsrExportWriter $writer): void
    {
        $request = $this->findDsrRequest($ref->recordId, $ref->tenantId);
        if ($request === null) {
            return;
        }

        // Export request lifecycle metadata only; omit internal dry_run_report, hashes, and export_path.
        $writer->addJson("dsr_requests/{$request->id}.json", [
            'id' => $request->id,
            'type' => $request->type->value,
            'status' => $request->status->value,
            'verification_method' => $request->verification_method?->value,
            'verified_at' => $request->verified_at?->toIso8601String(),
            'received_at' => $request->received_at->toIso8601String(),
            'due_at' => $request->due_at->toIso8601String(),
            'completed_at' => $request->completed_at?->toIso8601String(),
        ]);
    }

    public function plan(PrivacyRecordRef $ref, ErasureStrategy $strategy): ErasurePlanItem
    {
        return new ErasurePlanItem(
            resource: self::RESOURCE_NAME,
            recordId: $ref->recordId,
            role: $ref->role,
            action: 'anonymise',
            fieldPaths: self::ENCRYPTED_CLEARABLE_FIELDS,
            tenantId: $ref->tenantId,
            matchedBy: $ref->matchedBy,
        );
    }

    public function erase(ErasurePlanItem $item): ErasureOutcome
    {
        if ($item->action === 'withheld') {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'withheld');
        }

        $request = $this->findDsrRequest($item->recordId, $item->tenantId);
        if ($request === null) {
            return new ErasureOutcome(self::RESOURCE_NAME, $item->recordId, 'anonymised');
        }

        if ($item->action === 'delete') {
            $fileResult = $this->deleteFiles($this->files($request));
            if ($fileResult['errors'] > 0) {
                $this->logFileDeleteFailure($request->id, $fileResult['errors']);

                return new ErasureOutcome(
                    resource: self::RESOURCE_NAME,
                    recordId: $request->id,
                    status: 'failed',
                    filesDeleted: $fileResult['deleted'],
                    fileErrors: $fileResult['errors'],
                    error: 'file_delete_failed',
                );
            }

            DB::transaction(function () use ($request): void {
                $this->resolvePrivacyManager()->indexer()->deleteForRecord(
                    self::RESOURCE_NAME,
                    $request->id,
                    $request->tenant_id,
                );
                $request->delete();
            });

            return new ErasureOutcome(
                resource: self::RESOURCE_NAME,
                recordId: $request->id,
                status: 'deleted',
                filesDeleted: $fileResult['deleted'],
                fileErrors: 0,
            );
        }

        $this->anonymise($request, AnonymisationPlan::make(Anonymiser::null()));

        return new ErasureOutcome(self::RESOURCE_NAME, $request->id, 'anonymised');
    }

    /**
     * @param  iterable<StoredFileRef>  $refs
     * @return array{deleted: int, errors: int}
     */
    private function deleteFiles(iterable $refs): array
    {
        $deleted = 0;
        $errors = 0;

        foreach ($refs as $ref) {
            try {
                $disk = Storage::disk($ref->disk);
                if (! $disk->exists($ref->path)) {
                    continue;
                }

                if (! $disk->delete($ref->path)) {
                    $errors++;
                } else {
                    $deleted++;
                }
            } catch (Throwable) {
                $errors++;
            }
        }

        return ['deleted' => $deleted, 'errors' => $errors];
    }

    private function findDsrRequest(string $id, ?string $tenantId): ?FormDsrRequest
    {
        $query = FormDsrRequest::query()->whereKey($id);
        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        return $query->first();
    }

    private function requireDsrRequest(Model $record): FormDsrRequest
    {
        if (! $record instanceof FormDsrRequest) {
            throw new InvalidArgumentException(self::class.' expects an instance of '.FormDsrRequest::class.'.');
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

    private function exportDisk(): string
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return 'local';
        }

        $configured = $container->make('config')->get('form-builder.privacy.dsr.export_disk', 'local');

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : 'local';
    }

    private function logFileDeleteFailure(string $requestId, int $errorCount): void
    {
        try {
            if ($this->resolveContainer()->bound('log')) {
                Log::warning('Skipping DSR request deletion because export file deletion failed.', [
                    'resource' => self::RESOURCE_NAME,
                    'request_id' => $requestId,
                    'file_errors' => $errorCount,
                ]);
            }
        } catch (Throwable) {
            // Logging failures must not alter the skip-on-file-error safety guarantee.
        }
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
