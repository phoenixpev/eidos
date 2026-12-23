<?php

declare(strict_types=1);

namespace Eidos\Forms\Submissions;

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\Submissions\SubmissionSendCancelled;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\FormSubmissionTransition;
use Eidos\Forms\Persistence\DatabaseIdempotencyStore;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Eidos\Forms\Persistence\IdempotencyKey;
use Eidos\Forms\Persistence\IdempotencyStore;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Coordinates the Gmail-style undo-send window by reconciling `form_submissions`
 * with the existing `DeferredSubmissionStore` (`form_deferred_submissions`).
 *
 * Intentionally does NOT create a second queue store.
 */
final class UndoSendCoordinator
{
    public const DEFAULT_MIN_SECONDS = 3;

    public const DEFAULT_MAX_SECONDS = 30;

    public const DEFAULT_CLOCK_SKEW_MS = 500;

    public const CANCELLED_IDEMPOTENCY_HASH_META_KEY = 'cancelled_idempotency_hash';

    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    public function __construct(
        private readonly DeferredSubmissionStore $deferredStore,
        private readonly ?ConnectionResolverInterface $db = null,
        private readonly ?Container $container = null,
    ) {}

    public function resolveClockSkewMs(): int
    {
        return max(0, $this->readIntConfig('form-builder.undo_send.clock_skew_ms', self::DEFAULT_CLOCK_SKEW_MS));
    }

    public function resolveWindowSeconds(?int $configuredSeconds = null, ?string $queueConnection = null): int
    {
        $seconds = $configuredSeconds;
        if ($seconds === null) {
            $raw = $this->readConfig('form-builder.undo_send.default_seconds');
            if ($raw === null) {
                return 0;
            }
            $seconds = is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : 0);
        }

        if ($seconds <= 0) {
            return 0;
        }

        $min = max(1, $this->readIntConfig('form-builder.undo_send.min_seconds', self::DEFAULT_MIN_SECONDS));
        $max = max($min, $this->readIntConfig('form-builder.undo_send.max_seconds', self::DEFAULT_MAX_SECONDS));
        if ($seconds < $min || $seconds > $max) {
            throw new InvalidArgumentException("Undo-send window must be between {$min} and {$max} seconds.");
        }

        if ($this->isSyncQueue($queueConnection)) {
            return 0;
        }

        return $seconds;
    }

    public function isSyncQueue(?string $connectionName = null): bool
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return false;
        }

        $config = $container->make('config');
        $resolvedConnection = $connectionName;
        if ($resolvedConnection === null || trim($resolvedConnection) === '') {
            $configured = $config->get('form-builder.deferred_submissions.queue_connection')
                ?? $config->get('queue.default', 'sync');
            $resolvedConnection = is_string($configured) ? $configured : 'sync';
        }

        $driver = $config->get("queue.connections.{$resolvedConnection}.driver", $resolvedConnection);

        return is_string($driver) && strtolower(trim($driver)) === 'sync';
    }

    /**
     * Build the wire shape matching TS `QueuedSubmissionState`.
     *
     * @return array{
     *     id: string,
     *     reference: string,
     *     processingStatus: string,
     *     releaseAt: string|null,
     *     serverNow: string,
     *     statusUrl: string,
     *     cancelUrl: string|null,
     * }
     */
    public function buildQueuedState(
        FormSubmission $submission,
        string $statusUrl,
        ?string $cancelUrl = null,
    ): array {
        $now = CarbonImmutable::now('UTC');
        $isPending = $submission->processing_status === 'pending';

        return [
            'id' => $submission->id,
            'reference' => $submission->reference,
            'processingStatus' => $submission->processing_status,
            'releaseAt' => $isPending ? $submission->release_at?->toIso8601String() : null,
            'serverNow' => $now->format('Y-m-d\TH:i:s.v\Z'),
            'statusUrl' => $statusUrl,
            'cancelUrl' => $isPending ? $cancelUrl : null,
        ];
    }

    /**
     * Atomically cancel a pending submission and reconcile its linked `form_deferred_submissions` record.
     *
     * @return array{processingStatus: 'cancelled', alreadyCancelled: bool, deferredCancelled: bool}
     *
     * @throws FormBuilderException
     */
    public function cancel(
        FormSubmission $submission,
        ContextTokenPayload $context,
        ?string $deferredSubmissionId = null,
    ): array {
        $cancelledHash = $this->assertCancelAuthorized($submission, $context);

        $connection = $this->db !== null ? $this->db->connection() : DB::connection();
        $now = CarbonImmutable::now('UTC');
        $skewMs = $this->resolveClockSkewMs();
        $cutoff = $now->addMilliseconds($skewMs)->toDateTimeString();
        $nowString = $now->toDateTimeString();
        $deferredTable = $this->deferredStore->tableName();
        $transitionsTable = $this->transitionsTableName();
        // Perform schema metadata checks outside the locked transaction so Postgres never aborts on metadata checks.
        $hasDeferredTable = $connection instanceof Connection && $this->hasTable($connection, $deferredTable);
        $hasTransitionsTable = $connection instanceof Connection && $this->hasTable($connection, $transitionsTable);
        /** @var array<string, mixed> $persistedMeta */
        $persistedMeta = [];

        /** @var array{processingStatus: 'cancelled', alreadyCancelled: bool, deferredCancelled: bool} $outcome */
        $outcome = $connection->transaction(function () use (
            $connection,
            $submission,
            $context,
            $cancelledHash,
            $deferredSubmissionId,
            $deferredTable,
            $hasDeferredTable,
            $hasTransitionsTable,
            $cutoff,
            $nowString,
            &$persistedMeta,
        ): array {
            $submissionsTable = $submission->getTable();
            $existingRow = $this->applyTenantScope($connection->table($submissionsTable), $submission->tenant_id)
                ->where('id', $submission->id)
                ->lockForUpdate()
                ->first(['meta']);

            $updatedMeta = $this->decodeMeta(
                $existingRow !== null && property_exists($existingRow, 'meta')
                    ? $existingRow->meta
                    : $submission->meta,
            );
            $updatedMeta[self::CANCELLED_IDEMPOTENCY_HASH_META_KEY] = $cancelledHash;

            $affected = $this->applyTenantScope($connection->table($submissionsTable), $submission->tenant_id)
                ->where('id', $submission->id)
                ->where('processing_status', 'pending')
                ->whereNotNull('release_at')
                ->where('release_at', '>', $cutoff)
                ->update([
                    'processing_status' => 'cancelled',
                    'payload' => null,
                    'display_snapshot' => null,
                    'index_data' => null,
                    'search_text' => null,
                    'guest_email' => null,
                    'guest_email_hash' => null,
                    'idempotency_key' => null,
                    'meta' => json_encode($updatedMeta, JSON_THROW_ON_ERROR),
                    'updated_at' => $nowString,
                ]);

            if ($affected !== 1) {
                $current = $this->applyTenantScope($connection->table($submissionsTable), $submission->tenant_id)
                    ->where('id', $submission->id)
                    ->first(['processing_status', 'idempotency_key', 'meta']);

                $currentStatus = $current !== null && property_exists($current, 'processing_status') && is_string($current->processing_status)
                    ? $current->processing_status
                    : $submission->processing_status;

                if ($currentStatus === 'cancelled') {
                    $currentIdempotencyKey = $current !== null && property_exists($current, 'idempotency_key') && is_string($current->idempotency_key)
                        ? $current->idempotency_key
                        : null;
                    $currentMeta = $current !== null && property_exists($current, 'meta')
                        ? $current->meta
                        : null;

                    if (
                        $current === null
                        || ! $this->isIdempotencyTokenAuthorized(
                            context: $context,
                            processingStatus: $currentStatus,
                            storedIdempotencyKey: $currentIdempotencyKey,
                            rawMeta: $currentMeta,
                            expectedCancelledHash: $cancelledHash,
                        )
                    ) {
                        $this->logCancelRejected($submission, 'idempotency_mismatch');

                        throw new FormBuilderException(
                            message: 'The form context token cannot cancel this submission.',
                            errorCode: FormErrorCode::InvalidContextToken->value,
                            statusCode: 403,
                        );
                    }

                    return [
                        'processingStatus' => 'cancelled',
                        'alreadyCancelled' => true,
                        'deferredCancelled' => false,
                    ];
                }

                throw new FormBuilderException(
                    message: 'The undo window has expired and this submission can no longer be cancelled.',
                    errorCode: FormErrorCode::NotCancellable->value,
                    statusCode: 409,
                    details: [
                        'reason' => 'undo_window_expired',
                        'processingStatus' => $currentStatus,
                    ],
                );
            }

            $persistedMeta = $updatedMeta;

            $deferredCancelled = $hasDeferredTable && $this->cancelDeferredRow(
                connection: $connection,
                deferredTable: $deferredTable,
                submission: $submission,
                context: $context,
                idempotencyKey: $context->idempotencyKey,
                explicitDeferredId: $deferredSubmissionId,
                nowString: $nowString,
            );

            if ($hasTransitionsTable) {
                $transition = new FormSubmissionTransition;
                $connectionName = $connection->getName();
                if ($connectionName !== null && $connectionName !== '') {
                    $transition->setConnection($connectionName);
                }
                $transition->fill([
                    'tenant_id' => $submission->tenant_id,
                    'submission_id' => $submission->id,
                    'workflow' => $submission->workflow,
                    'transition' => 'cancelled',
                    'from_status' => $submission->status,
                    'to_status' => $submission->status,
                    'stage' => $submission->workflow_stage,
                    'round' => max(1, (int) ($submission->workflow_round ?? 1)),
                    'actor_type' => null,
                    'actor_id' => null,
                    'actor_label' => null,
                    'comment' => null,
                    'meta' => [
                        'reason' => 'undo',
                        'deferred_cancelled' => $deferredCancelled,
                    ],
                ]);
                $transition->save();
            }

            return [
                'processingStatus' => 'cancelled',
                'alreadyCancelled' => false,
                'deferredCancelled' => $deferredCancelled,
            ];
        });

        if (! $outcome['alreadyCancelled']) {
            $submission->processing_status = 'cancelled';
            $submission->payload = null;
            $submission->display_snapshot = null;
            $submission->index_data = null;
            $submission->search_text = null;
            $submission->guest_email = null;
            $submission->guest_email_hash = null;
            $submission->idempotency_key = null;
            $submission->meta = $persistedMeta;

            $this->releaseIdempotencyEntry($context->idempotencyKey, $submission->tenant_id, $submission->form_key);
            $this->dispatchCancelledEvent($connection, $submission);
        }

        return $outcome;
    }

    /**
     * Atomically claim a `pending` or `queued` submission for pipeline processing (CAS).
     */
    public function claimForProcessing(FormSubmission $submission): bool
    {
        $connection = $this->db !== null ? $this->db->connection() : DB::connection();
        $nowString = CarbonImmutable::now('UTC')->toDateTimeString();

        $affected = $this->applyTenantScope($connection->table($submission->getTable()), $submission->tenant_id)
            ->where('id', $submission->id)
            ->whereIn('processing_status', ['pending', 'queued'])
            ->update([
                'processing_status' => 'processing',
                'updated_at' => $nowString,
            ]);

        return $affected === 1;
    }

    /**
     * Claim any `form_submissions` row linked to a deferred submission before job execution.
     * Returns false only if a linked submission is already cancelled or could not be claimed due to cancellation.
     *
     * @param  array<string, mixed>|null  $deferredPayload
     */
    public function claimLinkedSubmissionForProcessing(object $deferredRow, ?array $deferredPayload = null): bool
    {
        $deferredStatus = DeferredSubmissionStore::stringProperty($deferredRow, 'status');
        if ($deferredStatus !== null && strtolower(trim($deferredStatus)) === 'cancelled') {
            return false;
        }

        $connection = $this->db !== null ? $this->db->connection() : DB::connection();
        if (! $connection instanceof Connection) {
            return true;
        }

        $model = new FormSubmission;
        $submissionsTable = $model->getTable();
        if (! $this->hasTable($connection, $submissionsTable)) {
            return true;
        }

        $tenantId = DeferredSubmissionStore::stringProperty($deferredRow, 'tenant_id');
        $formKey = DeferredSubmissionStore::stringProperty($deferredRow, 'form_key') ?? '';
        $idempotencyKey = DeferredSubmissionStore::stringProperty($deferredRow, 'idempotency_key') ?? '';
        $deferredId = DeferredSubmissionStore::stringProperty($deferredRow, 'id') ?? '';

        if ($formKey === '') {
            return true;
        }

        $linked = null;
        if ($idempotencyKey !== '') {
            $linked = $this->applyTenantScope($connection->table($submissionsTable), $tenantId)
                ->where('form_key', $formKey)
                ->where('idempotency_key', $idempotencyKey)
                ->first(['id', 'processing_status']);
        }

        // Avoid scanning unindexed JSON `meta->deferred_submission_id` on non-undo deferred jobs (PERF-3).
        if ($linked === null && $deferredId !== '' && $this->payloadSignalsUndoSend($deferredPayload)) {
            $linked = $this->applyTenantScope($connection->table($submissionsTable), $tenantId)
                ->where('form_key', $formKey)
                ->where('meta->deferred_submission_id', $deferredId)
                ->first(['id', 'processing_status']);
        }

        if ($linked === null || ! property_exists($linked, 'id') || ! is_string($linked->id)) {
            return true;
        }

        $status = property_exists($linked, 'processing_status') && is_string($linked->processing_status)
            ? strtolower(trim($linked->processing_status))
            : '';

        if ($status === 'cancelled') {
            return false;
        }

        if (! in_array($status, ['pending', 'queued'], true)) {
            return true;
        }

        $submission = new FormSubmission;
        $submission->id = $linked->id;
        $submission->tenant_id = TenantContext::normalize($tenantId);

        if ($this->claimForProcessing($submission)) {
            return true;
        }

        $recheck = $this->applyTenantScope($connection->table($submissionsTable), $tenantId)
            ->where('id', $linked->id)
            ->value('processing_status');

        return ! (is_string($recheck) && strtolower(trim($recheck)) === 'cancelled');
    }

    private function assertCancelAuthorized(FormSubmission $submission, ContextTokenPayload $context): string
    {
        $normalizedContextTenant = TenantContext::normalize($context->tenantId);
        $normalizedSubmissionTenant = TenantContext::normalize($submission->tenant_id);

        if ($normalizedContextTenant !== $normalizedSubmissionTenant) {
            $this->logCancelRejected($submission, 'tenant_mismatch');

            throw new FormBuilderException(
                message: 'The form context token is invalid for this submission.',
                errorCode: FormErrorCode::InvalidContextToken->value,
                statusCode: 403,
            );
        }

        if (! hash_equals($submission->form_key, $context->formId)) {
            $this->logCancelRejected($submission, 'form_mismatch');

            throw new FormBuilderException(
                message: 'The form context token does not match this form.',
                errorCode: FormErrorCode::InvalidContextToken->value,
                statusCode: 403,
            );
        }

        if ($context->idempotencyKey === '') {
            $this->logCancelRejected($submission, 'missing_idempotency_key');

            throw new FormBuilderException(
                message: 'The form context token cannot cancel this submission.',
                errorCode: FormErrorCode::InvalidContextToken->value,
                statusCode: 403,
            );
        }

        $expectedCancelledHash = $this->computeCancelledIdempotencyHash($submission, $context->idempotencyKey);

        if (! $this->isIdempotencyTokenAuthorized(
            context: $context,
            processingStatus: $submission->processing_status,
            storedIdempotencyKey: $submission->idempotency_key,
            rawMeta: $submission->meta,
            expectedCancelledHash: $expectedCancelledHash,
        )) {
            $this->logCancelRejected($submission, 'idempotency_mismatch');

            throw new FormBuilderException(
                message: 'The form context token cannot cancel this submission.',
                errorCode: FormErrorCode::InvalidContextToken->value,
                statusCode: 403,
            );
        }

        return $expectedCancelledHash;
    }

    private function isIdempotencyTokenAuthorized(
        ContextTokenPayload $context,
        string $processingStatus,
        ?string $storedIdempotencyKey,
        mixed $rawMeta,
        string $expectedCancelledHash,
    ): bool {
        if ($context->idempotencyKey === '') {
            return false;
        }

        if ($storedIdempotencyKey !== null && $storedIdempotencyKey !== '') {
            return hash_equals($storedIdempotencyKey, $context->idempotencyKey);
        }

        if ($processingStatus !== 'cancelled' || $storedIdempotencyKey !== null) {
            return false;
        }

        $meta = $this->decodeMeta($rawMeta);
        $storedHash = $meta[self::CANCELLED_IDEMPOTENCY_HASH_META_KEY] ?? null;
        if (! is_string($storedHash) || $storedHash === '') {
            return false;
        }

        return hash_equals($storedHash, $expectedCancelledHash);
    }

    public function computeCancelledIdempotencyHash(
        FormSubmission $submission,
        string $idempotencyKey,
    ): string {
        $canonical = DeferredSubmissionStore::computeIdempotencyHash(
            TenantContext::normalize($submission->tenant_id),
            $submission->form_key,
            $idempotencyKey,
        );

        return hash_hmac('sha256', $canonical, $this->resolveCancelIdempotencyKey());
    }

    private function resolveCancelIdempotencyKey(): string
    {
        return KeyDerivation::deriveKey(
            info: KeyDerivation::INFO_UNDO_CANCEL_IDEM,
            allowAppKeyFallback: true,
            container: $this->resolveContainer(),
        );
    }

    private function hasTable(Connection $connection, string $table): bool
    {
        $cacheKey = ($connection->getName() ?? 'default').':'.$table;
        if (! array_key_exists($cacheKey, $this->tableExistsCache)) {
            $this->tableExistsCache[$cacheKey] = $connection->getSchemaBuilder()->hasTable($table);
        }

        return $this->tableExistsCache[$cacheKey];
    }

    /**
     * @param  array<string, mixed>|null  $deferredPayload
     */
    private function payloadSignalsUndoSend(?array $deferredPayload): bool
    {
        if ($deferredPayload === null || $deferredPayload === []) {
            return false;
        }

        if (($deferredPayload['undoSend'] ?? $deferredPayload['undo_send'] ?? false) === true) {
            return true;
        }

        $windowSeconds = $deferredPayload['undoSendSeconds'] ?? $deferredPayload['undo_send_seconds'] ?? null;

        return (is_int($windowSeconds) && $windowSeconds > 0)
            || (isset($deferredPayload['undoSendSubmissionId']) && is_string($deferredPayload['undoSendSubmissionId']) && $deferredPayload['undoSendSubmissionId'] !== '')
            || (isset($deferredPayload['deferred_submission_id']) && is_string($deferredPayload['deferred_submission_id']) && $deferredPayload['deferred_submission_id'] !== '');
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeMeta(mixed $rawMeta): array
    {
        $decoded = $rawMeta;
        if (is_string($rawMeta) && trim($rawMeta) !== '') {
            $decoded = json_decode($rawMeta, true);
        }

        if (! is_array($decoded)) {
            return [];
        }

        $meta = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $meta[$key] = $value;
            }
        }

        return $meta;
    }

    private function cancelDeferredRow(
        object $connection,
        string $deferredTable,
        FormSubmission $submission,
        ContextTokenPayload $context,
        string $idempotencyKey,
        ?string $explicitDeferredId,
        string $nowString,
    ): bool {
        if (! $connection instanceof Connection) {
            return false;
        }

        $meta = is_array($submission->meta) ? $submission->meta : [];
        $metaDeferredId = isset($meta['deferred_submission_id']) && is_string($meta['deferred_submission_id']) && $meta['deferred_submission_id'] !== ''
            ? $meta['deferred_submission_id']
            : null;
        $targetDeferredId = ($explicitDeferredId !== null && $explicitDeferredId !== '')
            ? $explicitDeferredId
            : $metaDeferredId;

        // Always bind deferred lookup to both idempotency_hash and owner_key to close IDOR even when targetDeferredId is supplied.
        $idempotencyHash = DeferredSubmissionStore::computeIdempotencyHash(
            $submission->tenant_id,
            $submission->form_key,
            $idempotencyKey,
        );

        $query = $this->applyTenantScope($connection->table($deferredTable), $submission->tenant_id)
            ->where('form_key', $submission->form_key)
            ->where('idempotency_hash', $idempotencyHash)
            ->where('owner_key', $context->ownerKey);

        if ($targetDeferredId !== null && Str::isUuid($targetDeferredId)) {
            $query->where('id', $targetDeferredId);
        }

        $row = $query->lockForUpdate()->first(['id', 'status']);
        if ($row === null || ! property_exists($row, 'id') || ! is_string($row->id)) {
            return false;
        }

        $rowStatus = property_exists($row, 'status') && is_string($row->status)
            ? strtolower(trim($row->status))
            : '';

        if ($rowStatus === 'processing' || $rowStatus === 'completed') {
            throw new FormBuilderException(
                message: 'The deferred submission is already being processed and can no longer be cancelled.',
                errorCode: FormErrorCode::NotCancellable->value,
                statusCode: 409,
                details: [
                    'reason' => 'deferred_already_'.$rowStatus,
                    'processingStatus' => $rowStatus,
                ],
            );
        }

        if (! in_array($rowStatus, ['pending', 'queued', 'scheduled'], true)) {
            return false;
        }

        // form_deferred_submissions.payload and idempotency_key are NOT NULL in the shipped migration stub;
        // scrub both to empty string and rotate idempotency_hash so the user can resubmit safely.
        $releasedHash = hash('sha256', 'cancelled:'.$row->id.':'.Str::uuid()->toString());
        $updated = $this->applyTenantScope($connection->table($deferredTable), $submission->tenant_id)
            ->where('id', $row->id)
            ->where('idempotency_hash', $idempotencyHash)
            ->where('owner_key', $context->ownerKey)
            ->whereIn('status', ['pending', 'queued', 'scheduled'])
            ->update([
                'status' => 'cancelled',
                'payload' => '',
                'idempotency_key' => '',
                'idempotency_hash' => $releasedHash,
                'updated_at' => $nowString,
            ]);

        return $updated === 1;
    }

    private function releaseIdempotencyEntry(string $idempotencyKey, ?string $tenantId, ?string $formKey = null): void
    {
        if (trim($idempotencyKey) === '') {
            return;
        }

        $container = $this->resolveContainer();

        try {
            $cacheStore = $container->bound(IdempotencyStore::class)
                ? $container->make(IdempotencyStore::class)
                : new IdempotencyStore;
            $cacheStore->forget($idempotencyKey, $tenantId);
        } catch (Throwable $exception) {
            try {
                if ($container->bound('log')) {
                    Log::warning('Failed to release idempotency cache entry after undo-send cancel.', [
                        'idempotency_key_hash' => hash('sha256', $idempotencyKey),
                        'exception' => $exception::class,
                    ]);
                }
            } catch (Throwable) {
                // Logging failures must never break cancel completion.
            }
        }

        try {
            $dbStore = $container->bound(DatabaseIdempotencyStore::class)
                ? $container->make(DatabaseIdempotencyStore::class)
                : new DatabaseIdempotencyStore;

            if ($formKey !== null && trim($formKey) !== '') {
                $dbStore->releaseCompleted(new IdempotencyKey(
                    tenantId: TenantContext::normalize($tenantId),
                    formKey: $formKey,
                    key: $idempotencyKey,
                ));
            } else {
                $dbStore->deleteByKey($idempotencyKey, $tenantId);
            }
        } catch (Throwable $exception) {
            try {
                if ($container->bound('log')) {
                    Log::warning('Failed to release durable idempotency entry after undo-send cancel.', [
                        'idempotency_key_hash' => hash('sha256', $idempotencyKey),
                        'exception' => $exception::class,
                    ]);
                }
            } catch (Throwable) {
                // Logging failures must never break cancel completion.
            }
        }
    }

    private function logCancelRejected(FormSubmission $submission, string $reason): void
    {
        try {
            if ($this->resolveContainer()->bound('log')) {
                Log::warning('form_builder.undo_send.cancel_rejected', [
                    'submission_id' => $submission->id,
                    'form_key' => $submission->form_key,
                    'reason' => $reason,
                ]);
            }
        } catch (Throwable) {
            // Never mask authorization exception with logging errors.
        }
    }

    private function dispatchCancelledEvent(object $connection, FormSubmission $submission): void
    {
        $container = $this->resolveContainer();
        if (! $container->bound(Dispatcher::class)) {
            return;
        }

        $dispatcher = $container->make(Dispatcher::class);
        $dispatch = static function () use ($dispatcher, $submission): void {
            $dispatcher->dispatch(new SubmissionSendCancelled($submission));
        };

        if ($connection instanceof Connection && $connection->transactionLevel() > 0) {
            $connection->afterCommit($dispatch);

            return;
        }

        $dispatch();
    }

    private function applyTenantScope(Builder $query, ?string $tenantId): Builder
    {
        $normalized = TenantContext::normalize($tenantId);

        return $normalized === null
            ? $query->whereNull('tenant_id')
            : $query->where('tenant_id', $normalized);
    }

    private function transitionsTableName(): string
    {
        $raw = $this->readConfig('form-builder.submissions.transitions_table');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'form_submission_transitions';
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }

    private function readConfig(string $key): mixed
    {
        $container = $this->resolveContainer();

        return $container->bound('config') ? $container->make('config')->get($key) : null;
    }

    private function readIntConfig(string $key, int $default): int
    {
        $raw = $this->readConfig($key);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : $default);
    }
}
