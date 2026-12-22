<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Destinations\DeliveryStatus;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Events\DataSubjectRequestCompleted;
use Eidos\Forms\Events\DataSubjectRequestCreated;
use Eidos\Forms\Events\DataSubjectRequestOverdue;
use Eidos\Forms\Events\DataSubjectRequestPlanned;
use Eidos\Forms\Events\DataSubjectRequestRejected;
use Eidos\Forms\Events\DataSubjectRequestVerified;
use Eidos\Forms\Events\SubjectDataErased;
use Eidos\Forms\Events\SubjectDataExported;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\Models\FormDsrRequest;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Resources\DsrRequestsPrivacyResource;
use Eidos\Forms\Privacy\Resources\SubmissionsPrivacyResource;
use Eidos\Forms\Privacy\Retention\LegalHoldService;
use Eidos\Forms\Privacy\Retention\LegalHoldSubjectRef;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

final class DsrService
{
    private const HOLD_CHUNK_SIZE = 500;

    private readonly Container $container;

    private ?string $lastExportPassword = null;

    public function __construct(
        private readonly PrivacyManager $privacy,
        private readonly SubjectNormalizer $normalizer,
        private readonly SubjectIndex $index,
        private readonly LegalHoldService $legalHolds,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function create(
        DsrType $type,
        SubjectIdentity $subject,
        ?DsrVerification $verification = null,
        ?Authenticatable $requestedBy = null,
        ?DateTimeInterface $receivedAt = null,
        int|string|null $tenantId = null,
    ): FormDsrRequest {
        if ($subject->isEmpty()) {
            throw InvalidPrivacyStateException::invalidState('At least one subject identifier or user reference is required.');
        }

        $normalizedTenant = TenantContext::normalize($tenantId ?? $subject->tenantId());
        $subject->tenant($normalizedTenant);

        $received = $receivedAt !== null ? CarbonImmutable::instance($receivedAt) : CarbonImmutable::now();
        $responseDays = max(1, $this->readIntConfig('form-builder.privacy.dsr.response_days', 30));

        $request = new FormDsrRequest;
        $request->tenant_id = $normalizedTenant;
        $request->type = $type;
        $request->status = DsrStatus::Received;
        $request->subject_identifiers = $subject->toEncryptedPayload();
        $request->subject_hashes = $this->normalizer->hashesForIdentity($subject);
        $request->subject_user_type = $subject->userType();
        $request->subject_user_id = $subject->userId();
        $request->requested_by_type = $requestedBy !== null ? $requestedBy::class : null;
        $request->requested_by_id = $requestedBy !== null ? (string) $requestedBy->getAuthIdentifier() : null;
        $request->received_at = $received;
        $request->due_at = $received->addDays($responseDays);
        $request->save();

        $this->dispatch(new DataSubjectRequestCreated($request));

        if ($verification !== null) {
            return $this->verify($request, $verification, $requestedBy);
        }

        return $request;
    }

    public function verify(
        FormDsrRequest $request,
        DsrVerification $verification,
        ?Authenticatable $by = null,
    ): FormDsrRequest {
        if ($request->status !== DsrStatus::Received) {
            throw InvalidPrivacyStateException::invalidState("Cannot verify DSR request in status [{$request->status->value}].");
        }

        $request->verification_method = $verification->method;
        $request->verification_note = $verification->note;
        $request->verified_by_type = $by !== null ? $by::class : null;
        $request->verified_by_id = $by !== null ? (string) $by->getAuthIdentifier() : null;
        $request->verified_at = CarbonImmutable::now();
        $request->status = DsrStatus::Verified;
        $request->save();

        $this->dispatch(new DataSubjectRequestVerified($request));

        return $request;
    }

    /**
     * Build and persist a deterministic dry-run plan for access or erasure requests.
     *
     * Legal holds strictly override erasure and mark affected records as `withheld`.
     *
     * @param  list<string>  $excludedRecordIds
     */
    public function dryRun(
        FormDsrRequest $request,
        ?Authenticatable $by = null,
        bool $scan = false,
        array $excludedRecordIds = [],
    ): DsrReport {
        $allowedStatuses = [
            DsrStatus::Verified->value,
            DsrStatus::Planned->value,
            DsrStatus::Failed->value,
        ];

        if (! in_array($request->status->value, $allowedStatuses, true)) {
            throw InvalidPrivacyStateException::invalidState("Cannot plan DSR request in status [{$request->status->value}].");
        }

        $affected = FormDsrRequest::query()
            ->whereKey($request->id)
            ->whereIn('status', $allowedStatuses)
            ->update(['status' => DsrStatus::Planning->value]);

        if ($affected === 0) {
            throw InvalidPrivacyStateException::invalidState("Cannot plan DSR request in status [{$request->status->value}].");
        }

        $request->status = DsrStatus::Planning;
        $request->syncOriginalAttribute('status');

        try {
            $report = $this->buildReport($request, $scan, $excludedRecordIds);

            $request->dry_run_report = $report->toArray();
            $request->dry_run_hash = $report->hash;
            $request->dry_run_by_type = $by !== null ? $by::class : null;
            $request->dry_run_by_id = $by !== null ? (string) $by->getAuthIdentifier() : null;
            $request->dry_run_at = $report->generatedAt;
            $request->status = DsrStatus::Planned;
            $request->save();

            $this->dispatch(new DataSubjectRequestPlanned($request, $report->hash));

            return $report;
        } catch (Throwable $exception) {
            $request->status = DsrStatus::Failed;
            $request->result = ['error' => $exception::class];
            $request->save();

            throw $exception;
        }
    }

    /**
     * Execute erasure ONLY after validating the confirmed dry-run hash (`<= 24h`),
     * optional four-eyes separation, fresh re-planning (`409 plan_changed`), and
     * per-record legal hold re-checks immediately before mutation.
     *
     * @throws InvalidPrivacyStateException
     */
    public function execute(
        FormDsrRequest $request,
        string $confirmHash,
        ?Authenticatable $by = null,
    ): FormDsrRequest {
        if ($request->type !== DsrType::Erasure) {
            throw InvalidPrivacyStateException::invalidState('Only erasure requests can be executed with execute().');
        }

        if ($request->status !== DsrStatus::Planned) {
            throw InvalidPrivacyStateException::invalidState("Cannot execute DSR request in status [{$request->status->value}].");
        }

        if ($request->dry_run_hash === null || $request->dry_run_at === null || ! is_array($request->dry_run_report)) {
            throw InvalidPrivacyStateException::invalidState('A confirmed dry-run plan is required before executing erasure.');
        }

        $validMinutes = max(1, $this->readIntConfig('form-builder.privacy.dsr.dry_run_valid_minutes', 1440));
        if ($request->dry_run_at->addMinutes($validMinutes)->lessThan(CarbonImmutable::now())) {
            throw InvalidPrivacyStateException::planExpired();
        }

        if ($this->readBoolConfig('form-builder.privacy.dsr.require_second_approver', false)) {
            if ($request->dry_run_by_id !== null) {
                if ($by === null) {
                    throw InvalidPrivacyStateException::secondApproverRequired();
                }

                $sameAuthor = $request->dry_run_by_type === $by::class
                    && $request->dry_run_by_id === (string) $by->getAuthIdentifier();
                if ($sameAuthor) {
                    throw InvalidPrivacyStateException::secondApproverRequired();
                }
            }
        }

        if (! hash_equals($request->dry_run_hash, trim($confirmHash))) {
            throw InvalidPrivacyStateException::planChanged('Provided confirmation hash does not match the stored dry-run plan.');
        }

        $storedReport = $request->dry_run_report;
        $scan = ($storedReport['scan'] ?? false) === true;
        $excludedIds = [];
        if (isset($storedReport['excluded_record_ids']) && is_array($storedReport['excluded_record_ids'])) {
            foreach ($storedReport['excluded_record_ids'] as $id) {
                if (is_string($id)) {
                    $excludedIds[] = $id;
                }
            }
        }

        // Re-verify the plan against live DB state and legal holds immediately before executing.
        $freshReport = $this->buildReport($request, $scan, $excludedIds);
        if (! hash_equals($request->dry_run_hash, $freshReport->hash)) {
            throw InvalidPrivacyStateException::planChanged();
        }

        $executedAt = CarbonImmutable::now();
        $executedByType = $by !== null ? $by::class : null;
        $executedById = $by !== null ? (string) $by->getAuthIdentifier() : null;

        $affected = FormDsrRequest::query()
            ->whereKey($request->id)
            ->where('status', DsrStatus::Planned->value)
            ->where('dry_run_hash', $request->dry_run_hash)
            ->update([
                'status' => DsrStatus::Processing->value,
                'executed_by_type' => $executedByType,
                'executed_by_id' => $executedById,
                'executed_at' => $executedAt,
            ]);

        if ($affected === 0) {
            throw InvalidPrivacyStateException::invalidState("Cannot execute DSR request in status [{$request->status->value}].");
        }

        $request->status = DsrStatus::Processing;
        $request->executed_by_type = $executedByType;
        $request->executed_by_id = $executedById;
        $request->executed_at = $executedAt;
        $request->syncOriginalAttributes(['status', 'executed_by_type', 'executed_by_id', 'executed_at']);

        /** @var array<string, array{deleted: int, anonymised: int, fields_purged: int, withheld: int, failed: int, files_deleted: int, file_errors: int}> $outcomes */
        $outcomes = [];
        $totalWithheld = 0;
        $erasedSubmissionIds = [];

        try {
            $resources = $this->privacy->subjectResources();
            $subjectHashes = $request->subject_hashes;

            foreach (array_chunk($freshReport->items, self::HOLD_CHUNK_SIZE) as $chunk) {
                /** @var array<int, LegalHoldSubjectRef> $liveHoldRefs */
                $liveHoldRefs = [];

                foreach ($chunk as $chunkIndex => $item) {
                    if (! isset($outcomes[$item->resource])) {
                        $outcomes[$item->resource] = [
                            'deleted' => 0,
                            'anonymised' => 0,
                            'fields_purged' => 0,
                            'withheld' => 0,
                            'failed' => 0,
                            'files_deleted' => 0,
                            'file_errors' => 0,
                        ];
                    }

                    if ($item->action === 'withheld') {
                        continue;
                    }

                    $resource = $resources[$item->resource] ?? null;
                    if (! $resource instanceof SubjectDataResourceContract) {
                        continue;
                    }

                    // Final race-condition legal hold check batched per chunk immediately before mutating.
                    $liveRef = new PrivacyRecordRef(
                        resource: $item->resource,
                        recordId: $item->recordId,
                        role: $item->role === 'mention' ? 'mention' : 'subject',
                        matchedFieldPaths: $item->fieldPaths,
                        tenantId: $item->tenantId ?? $request->tenant_id,
                        formKey: $item->formKey,
                        submissionId: $item->submissionId ?? ($item->resource === 'form_submissions' ? $item->recordId : null),
                    );
                    $liveHoldRefs[$chunkIndex] = $liveRef->toLegalHoldRef($subjectHashes);
                }

                $liveHoldsByIdx = $this->legalHolds->matchingHoldsForChunk($liveHoldRefs, $request->tenant_id);

                foreach ($chunk as $chunkIndex => $item) {
                    $outcomes[$item->resource] ??= [
                        'deleted' => 0,
                        'anonymised' => 0,
                        'fields_purged' => 0,
                        'withheld' => 0,
                        'failed' => 0,
                        'files_deleted' => 0,
                        'file_errors' => 0,
                    ];

                    // Legal holds strictly override erasure.
                    if ($item->action === 'withheld') {
                        $outcomes[$item->resource]['withheld']++;
                        $totalWithheld++;

                        continue;
                    }

                    $resource = $resources[$item->resource] ?? null;
                    if (! $resource instanceof SubjectDataResourceContract) {
                        $outcomes[$item->resource]['failed']++;

                        continue;
                    }

                    if (isset($liveHoldsByIdx[$chunkIndex]) && $liveHoldsByIdx[$chunkIndex]->isNotEmpty()) {
                        $outcomes[$item->resource]['withheld']++;
                        $totalWithheld++;

                        continue;
                    }

                    $outcome = $resource->erase($item);
                    $outcomes[$item->resource]['files_deleted'] += $outcome->filesDeleted;
                    $outcomes[$item->resource]['file_errors'] += $outcome->fileErrors;

                    $outcomes[$item->resource][$outcome->status]++;

                    foreach ($outcome->erasedSubmissionIds as $subId) {
                        if (! in_array($subId, $erasedSubmissionIds, true)) {
                            $erasedSubmissionIds[] = $subId;
                        }
                    }
                }
            }

            $result = [
                'outcomes' => $outcomes,
                'withheld' => $totalWithheld,
                'erased_submission_ids' => $erasedSubmissionIds,
                'recipients' => $freshReport->recipients,
            ];

            $request->result = $result;
            $request->status = DsrStatus::Completed;
            $request->completed_at = CarbonImmutable::now();
            $request->save();

            $this->dispatch(new SubjectDataErased(
                requestId: $request->id,
                outcomes: $outcomes,
                erasedSubmissionIds: $erasedSubmissionIds,
                withheldCount: $totalWithheld,
                tenantId: $request->tenant_id,
            ));
            $this->dispatch(new DataSubjectRequestCompleted($request));

            return $request;
        } catch (Throwable $exception) {
            $request->status = DsrStatus::Failed;
            $request->result = ['error' => $exception::class, 'outcomes' => $outcomes];
            $request->save();

            throw $exception;
        }
    }

    /**
     * Build a portable encrypted (AES-256) ZIP archive for an access DSR request.
     *
     * Retrieve the one-time encryption password immediately via `consumeLastExportPassword()`.
     * The password is never persisted or logged.
     */
    public function export(
        FormDsrRequest $request,
        ?Authenticatable $by = null,
        bool $includePdf = false,
    ): FormDsrRequest {
        if ($request->type !== DsrType::Access) {
            throw InvalidPrivacyStateException::invalidState('Only access requests can be exported with export().');
        }

        $allowedStatuses = [
            DsrStatus::Verified->value,
            DsrStatus::Planned->value,
            DsrStatus::Failed->value,
        ];

        if (! in_array($request->status->value, $allowedStatuses, true)) {
            throw InvalidPrivacyStateException::invalidState("Cannot export DSR request in status [{$request->status->value}].");
        }

        $encryptZip = $this->resolveZipEncryptionConfig();

        $this->lastExportPassword = null;
        $executedAt = CarbonImmutable::now();
        $executedByType = $by !== null ? $by::class : null;
        $executedById = $by !== null ? (string) $by->getAuthIdentifier() : null;

        $affected = FormDsrRequest::query()
            ->whereKey($request->id)
            ->whereIn('status', $allowedStatuses)
            ->update([
                'status' => DsrStatus::Processing->value,
                'executed_by_type' => $executedByType,
                'executed_by_id' => $executedById,
                'executed_at' => $executedAt,
            ]);

        if ($affected === 0) {
            throw InvalidPrivacyStateException::invalidState("Cannot export DSR request in status [{$request->status->value}].");
        }

        $request->status = DsrStatus::Processing;
        $request->executed_by_type = $executedByType;
        $request->executed_by_id = $executedById;
        $request->executed_at = $executedAt;
        $request->syncOriginalAttributes(['status', 'executed_by_type', 'executed_by_id', 'executed_at']);

        $disk = $this->readStringConfig('form-builder.privacy.dsr.export_disk', 'local');
        $ttlDays = max(1, $this->readIntConfig('form-builder.privacy.dsr.export_ttl_days', 7));

        $writer = new DsrExportWriter(encrypt: $encryptZip);
        $subject = $this->rehydrateIdentity($request);

        try {
            /** @var list<array{name: string, count: int, path: string}> $resourceManifest */
            $resourceManifest = [];
            /** @var array<string, int> $resourceCounts */
            $resourceCounts = [];
            /** @var array<string, true> $matchedSubmissionIds */
            $matchedSubmissionIds = [];
            $mentionsExcluded = 0;

            foreach ($this->privacy->subjectResources() as $resourceName => $resource) {
                $count = 0;
                foreach ($resource->locate($subject, $this->index) as $ref) {
                    if ($ref->role === 'mention') {
                        $mentionsExcluded++;

                        continue;
                    }

                    if ($ref->resource === SubmissionsPrivacyResource::RESOURCE_NAME && $ref->recordId !== '') {
                        $matchedSubmissionIds[$ref->recordId] = true;
                    } elseif ($ref->submissionId !== null && $ref->submissionId !== '') {
                        $matchedSubmissionIds[$ref->submissionId] = true;
                    }

                    $resource->export($ref, $writer);
                    $count++;
                }

                $resourceCounts[$resourceName] = $count;
                if ($count > 0) {
                    $resourceManifest[] = [
                        'name' => $resourceName,
                        'count' => $count,
                        'path' => "{$resourceName}/",
                    ];
                }
            }

            $map = $this->privacy->map();
            $processing = array_map(
                static fn ($entry): array => [
                    'form_key' => $entry->key,
                    'purpose' => $entry->purpose,
                    'lawful_basis' => $entry->lawfulBasis?->value,
                ],
                $map->forms(),
            );

            $writer->addJson('manifest.json', [
                'format_version' => '1',
                'request_id' => $request->id,
                'generated_at' => CarbonImmutable::now()->toIso8601String(),
                'subject' => ['identifiers' => $subject->displayList()],
                'resources' => $resourceManifest,
                'mentions_excluded' => $mentionsExcluded,
                'include_pdf' => $includePdf,
                'processing' => $processing,
            ]);

            $recipients = $this->aggregateRecipients(array_keys($matchedSubmissionIds), $request->tenant_id);
            $writer->addString(
                'recipients.json',
                json_encode($recipients, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
            );

            $archivePath = "dsr-exports/dsr-{$request->id}.zip";
            $finished = $writer->finish($disk, $archivePath);
            $this->lastExportPassword = $finished['password'];

            $request->export_path = $finished['path'];
            $request->export_expires_at = CarbonImmutable::now()->addDays($ttlDays);
            $request->result = [
                'resources' => $resourceCounts,
                'mentions_excluded' => $mentionsExcluded,
                'size_bytes' => $finished['size'],
                'files' => $finished['files'],
                'encrypted' => $finished['encrypted'],
            ];
            $request->status = DsrStatus::Completed;
            $request->completed_at = CarbonImmutable::now();
            $request->save();

            $this->dispatch(new SubjectDataExported(
                requestId: $request->id,
                resourceCounts: $resourceCounts,
                tenantId: $request->tenant_id,
            ));
            $this->dispatch(new DataSubjectRequestCompleted($request));

            return $request;
        } catch (Throwable $exception) {
            $writer->abort();
            $request->status = DsrStatus::Failed;
            $request->result = ['error' => $exception::class];
            $request->save();

            throw $exception;
        }
    }

    public function consumeLastExportPassword(): ?string
    {
        $password = $this->lastExportPassword;
        $this->lastExportPassword = null;

        return $password;
    }

    public function reject(FormDsrRequest $request, string $reason, ?Authenticatable $by = null): FormDsrRequest
    {
        if (! in_array($request->status, [DsrStatus::Received, DsrStatus::Verified, DsrStatus::Planned, DsrStatus::Failed], true)) {
            throw InvalidPrivacyStateException::invalidState("Cannot reject DSR request in status [{$request->status->value}].");
        }

        $request->status = DsrStatus::Rejected;
        $request->rejection_reason = trim($reason);
        $request->completed_at = CarbonImmutable::now();
        $request->save();

        $this->dispatch(new DataSubjectRequestRejected($request));

        return $request;
    }

    public function cancel(FormDsrRequest $request, ?string $reason = null, ?Authenticatable $by = null): FormDsrRequest
    {
        if (! in_array($request->status, [DsrStatus::Received, DsrStatus::Verified, DsrStatus::Planned], true)) {
            throw InvalidPrivacyStateException::invalidState("Cannot cancel DSR request in status [{$request->status->value}].");
        }

        $request->status = DsrStatus::Cancelled;
        $request->rejection_reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
        $request->completed_at = CarbonImmutable::now();
        $request->save();

        return $request;
    }

    /**
     * Find overdue non-terminal requests and dispatch `DataSubjectRequestOverdue` for each.
     *
     * @return Collection<int, FormDsrRequest>
     */
    public function flagOverdue(int|string|null $tenantId = null): Collection
    {
        $query = FormDsrRequest::query()
            ->where('due_at', '<', CarbonImmutable::now())
            ->whereNotIn('status', [
                DsrStatus::Completed->value,
                DsrStatus::Rejected->value,
                DsrStatus::Cancelled->value,
            ]);

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        /** @var Collection<int, FormDsrRequest> $overdue */
        $overdue = $query->get();

        foreach ($overdue as $request) {
            $this->dispatch(new DataSubjectRequestOverdue($request));
        }

        return $overdue;
    }

    /**
     * Clear encrypted `subject_identifiers` on completed requests past the retention window,
     * preserving `subject_hashes` for audit proof.
     */
    public function clearExpiredIdentifiers(?int $days = null): int
    {
        $effectiveDays = max(0, $days ?? $this->readIntConfig('form-builder.privacy.dsr.clear_identifiers_after_days', 30));
        $cutoff = CarbonImmutable::now()->subDays($effectiveDays);

        return FormDsrRequest::query()
            ->where('status', DsrStatus::Completed->value)
            ->whereNotNull('subject_identifiers')
            ->where('completed_at', '<=', $cutoff)
            ->update(['subject_identifiers' => null]);
    }

    /**
     * @param  list<string>  $excludedRecordIds
     */
    private function buildReport(
        FormDsrRequest $request,
        bool $scan,
        array $excludedRecordIds,
    ): DsrReport {
        $subject = $this->rehydrateIdentity($request);
        $strategy = ErasureStrategy::Delete;
        /** @var list<ErasurePlanItem> $items */
        $items = [];
        /** @var list<array{ref: PrivacyRecordRef, item: ErasurePlanItem}> $pendingChunk */
        $pendingChunk = [];
        $excludedLookup = array_fill_keys($excludedRecordIds, true);
        $subjectHashes = $request->subject_hashes;

        foreach ($this->privacy->subjectResources() as $resource) {
            foreach ($resource->locate($subject, $this->index) as $ref) {
                if (isset($excludedLookup[$ref->recordId])) {
                    continue;
                }

                // Never include the in-flight DSR request in its own plan/erasure;
                // encrypted identifiers stay until clearExpiredIdentifiers() or retention runs.
                if ($resource->name() === DsrRequestsPrivacyResource::RESOURCE_NAME && $ref->recordId === $request->id) {
                    continue;
                }

                $item = $resource->plan($ref, $strategy);
                if ($item->submissionId === null && $ref->submissionId !== null) {
                    $item = $item->withSubmissionId($ref->submissionId);
                }

                $pendingChunk[] = [
                    'ref' => $ref,
                    'item' => $item,
                ];

                if (count($pendingChunk) >= self::HOLD_CHUNK_SIZE) {
                    $this->flushReportChunk($pendingChunk, $request->type, $subjectHashes, $request->tenant_id, $items);
                    $pendingChunk = [];
                }
            }
        }

        $this->flushReportChunk($pendingChunk, $request->type, $subjectHashes, $request->tenant_id, $items);

        /** @var array<string, true> $matchedSubmissionIds */
        $matchedSubmissionIds = [];
        foreach ($items as $item) {
            if ($item->role === 'mention') {
                continue;
            }

            if ($item->resource === SubmissionsPrivacyResource::RESOURCE_NAME && $item->recordId !== '') {
                $matchedSubmissionIds[$item->recordId] = true;
            } elseif ($item->submissionId !== null && $item->submissionId !== '') {
                $matchedSubmissionIds[$item->submissionId] = true;
            }
        }

        $recipients = $this->aggregateRecipients(array_keys($matchedSubmissionIds), $request->tenant_id);
        $hash = DsrReport::computeHash($items, $recipients);

        return new DsrReport(
            hash: $hash,
            generatedAt: CarbonImmutable::now(),
            items: $items,
            recipients: $recipients,
            scan: $scan,
            excludedRecordIds: $excludedRecordIds,
        );
    }

    /**
     * Aggregate succeeded outbound destination deliveries for the subject's submissions,
     * grouped by `(endpoint_key, driver)`. Returns `[]` when no succeeded deliveries exist.
     *
     * @param  list<string>  $submissionIds
     * @return list<array{endpointKey: string, driver: string, deliveries: int, lastDeliveredAt: string}>
     */
    private function aggregateRecipients(array $submissionIds, ?string $tenantId): array
    {
        $cleanIds = array_values(array_unique(array_filter(
            $submissionIds,
            static fn (string $id): bool => $id !== '',
        )));
        if ($cleanIds === []) {
            return [];
        }

        $table = FormWebhookDelivery::configuredTable();
        if (! Schema::hasTable($table)) {
            return [];
        }

        sort($cleanIds);
        $normalizedTenant = TenantContext::normalize($tenantId);

        /** @var array<string, array{endpointKey: string, driver: string, deliveries: int, lastTimestamp: int, lastDeliveredAt: string}> $grouped */
        $grouped = [];

        foreach (array_chunk($cleanIds, self::HOLD_CHUNK_SIZE) as $chunk) {
            $query = DB::table($table)
                ->whereIn('submission_id', $chunk)
                ->where('status', DeliveryStatus::Succeeded->value);

            if ($normalizedTenant !== null) {
                $query->where('tenant_id', $normalizedTenant);
            } else {
                $query->whereNull('tenant_id');
            }

            foreach ($query->get(['endpoint_key', 'driver', 'completed_at', 'last_attempt_at', 'created_at']) as $row) {
                $endpointKey = property_exists($row, 'endpoint_key') && is_string($row->endpoint_key) ? $row->endpoint_key : '';
                $driver = property_exists($row, 'driver') && is_string($row->driver) ? $row->driver : '';
                if ($endpointKey === '' || $driver === '') {
                    continue;
                }

                $rawTimestamp = null;
                foreach (['completed_at', 'last_attempt_at', 'created_at'] as $column) {
                    if (property_exists($row, $column) && is_string($row->{$column}) && trim($row->{$column}) !== '') {
                        $rawTimestamp = $row->{$column};

                        break;
                    }
                }

                $epoch = 0;
                $iso = '';
                if ($rawTimestamp !== null) {
                    try {
                        $parsed = CarbonImmutable::parse($rawTimestamp, 'UTC')->setTimezone('UTC');
                        $epoch = $parsed->getTimestamp();
                        $iso = $parsed->toIso8601String();
                    } catch (Throwable) {
                        $epoch = 0;
                        $iso = '';
                    }
                }

                $groupKey = $endpointKey."\0".$driver;
                if (! isset($grouped[$groupKey])) {
                    $grouped[$groupKey] = [
                        'endpointKey' => $endpointKey,
                        'driver' => $driver,
                        'deliveries' => 1,
                        'lastTimestamp' => $epoch,
                        'lastDeliveredAt' => $iso,
                    ];

                    continue;
                }

                $grouped[$groupKey]['deliveries']++;
                if ($iso !== '' && ($grouped[$groupKey]['lastDeliveredAt'] === '' || $epoch >= $grouped[$groupKey]['lastTimestamp'])) {
                    $grouped[$groupKey]['lastTimestamp'] = $epoch;
                    $grouped[$groupKey]['lastDeliveredAt'] = $iso;
                }
            }
        }

        if ($grouped === []) {
            return [];
        }

        $recipients = array_map(
            static fn (array $entry): array => [
                'endpointKey' => $entry['endpointKey'],
                'driver' => $entry['driver'],
                'deliveries' => $entry['deliveries'],
                'lastDeliveredAt' => $entry['lastDeliveredAt'],
            ],
            array_values($grouped),
        );

        usort($recipients, static function (array $a, array $b): int {
            $cmp = strcmp($a['endpointKey'], $b['endpointKey']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp($a['driver'], $b['driver']);
        });

        return $recipients;
    }

    /**
     * @param  list<array{ref: PrivacyRecordRef, item: ErasurePlanItem}>  $chunk
     * @param  list<array{type: string, hash: string}>  $subjectHashes
     * @param  list<ErasurePlanItem>  $items
     */
    private function flushReportChunk(
        array $chunk,
        DsrType $type,
        array $subjectHashes,
        ?string $tenantId,
        array &$items,
    ): void {
        if ($chunk === []) {
            return;
        }

        $holdsByIdx = [];
        if ($type === DsrType::Erasure) {
            /** @var array<int, LegalHoldSubjectRef> $holdRefs */
            $holdRefs = [];
            foreach ($chunk as $idx => $entry) {
                $holdRefs[$idx] = $entry['ref']->toLegalHoldRef($subjectHashes);
            }

            $holdsByIdx = $this->legalHolds->matchingHoldsForChunk($holdRefs, $tenantId);
        }

        foreach ($chunk as $idx => $entry) {
            $item = $entry['item'];
            if (isset($holdsByIdx[$idx]) && $holdsByIdx[$idx]->isNotEmpty()) {
                /** @var list<string> $holdIds */
                $holdIds = $holdsByIdx[$idx]
                    ->pluck('id')
                    ->map(static fn (mixed $id): string => (string) $id)
                    ->values()
                    ->all();
                $item = $item->withheldByHolds($holdIds);
            }

            $items[] = $item;
        }
    }

    private function rehydrateIdentity(FormDsrRequest $request): SubjectIdentity
    {
        $payload = $request->subject_identifiers;
        if (is_array($payload)) {
            $identity = SubjectIdentity::fromEncryptedPayload($payload);
            $identity->tenant($request->tenant_id);

            return $identity;
        }

        $fallback = SubjectIdentity::make($request->tenant_id);
        if ($request->subject_user_type !== null && $request->subject_user_id !== null) {
            $fallback->userReference($request->subject_user_type, $request->subject_user_id);
        }

        return $fallback;
    }

    private function readIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private function resolveZipEncryptionConfig(): bool
    {
        if (! $this->container->bound('config')) {
            return true;
        }

        $value = $this->container->make('config')->get('form-builder.privacy.dsr.zip_encryption', true);

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                'aes256' => true,
                'none' => false,
                default => throw new InvalidArgumentException(
                    "Invalid form-builder.privacy.dsr.zip_encryption value [{$value}]; expected true, false, 'aes256', or 'none'.",
                ),
            };
        }

        throw new InvalidArgumentException(
            'Invalid form-builder.privacy.dsr.zip_encryption value of type ['.get_debug_type($value)."]; expected true, false, 'aes256', or 'none'.",
        );
    }

    private function readBoolConfig(string $key, bool $default): bool
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        return $this->container->make('config')->get($key, $default) === true;
    }

    private function readStringConfig(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private function dispatch(object $event): void
    {
        if ($this->container->bound(Dispatcher::class)) {
            $this->container->make(Dispatcher::class)->dispatch($event);
        }
    }
}
