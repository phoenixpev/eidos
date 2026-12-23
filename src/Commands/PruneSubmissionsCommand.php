<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Eidos\Forms\Submissions\UndoSendCoordinator;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class PruneSubmissionsCommand extends Command
{
    private const DEFAULT_TTL_HOURS = 24;

    private const DEFAULT_STUCK_MINUTES = 15;

    private const BATCH_SIZE = 500;

    protected $signature = 'form-builder:prune-submissions
        {--hours= : Delete expired transient submissions older than this many hours}
        {--recover-stuck-minutes=15 : Reconcile stuck pending/queued submissions past release_at by at least this many minutes (0 disables)}
        {--dry-run : Report how many expired transient submissions would be deleted without deleting them}';

    protected $description = 'Permanently delete expired transient Eidos form submissions and reconcile stuck queued submissions';

    public function handle(ConfigRepository $config): int
    {
        $rawHours = $this->option('hours');
        if ($rawHours !== null && $rawHours !== '') {
            $validatedHours = is_int($rawHours)
                ? ($rawHours >= 1 ? $rawHours : false)
                : (is_string($rawHours) ? filter_var($rawHours, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);

            if ($validatedHours === false) {
                $this->error('The --hours option must be a positive integer.');

                return self::FAILURE;
            }

            $hours = $validatedHours;
        } else {
            $configured = $config->get('form-builder.submissions.transient_ttl_hours', self::DEFAULT_TTL_HOURS);
            $hours = is_int($configured) && $configured >= 1
                ? $configured
                : (is_numeric($configured) && (int) $configured >= 1 ? (int) $configured : self::DEFAULT_TTL_HOURS);
        }

        $rawStuckMinutes = $this->option('recover-stuck-minutes');
        if ($rawStuckMinutes !== null && $rawStuckMinutes !== '') {
            $validatedMinutes = is_int($rawStuckMinutes)
                ? ($rawStuckMinutes >= 0 ? $rawStuckMinutes : false)
                : (is_string($rawStuckMinutes) ? filter_var($rawStuckMinutes, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false);

            if ($validatedMinutes === false) {
                $this->error('The --recover-stuck-minutes option must be a non-negative integer.');

                return self::FAILURE;
            }

            $stuckMinutes = $validatedMinutes;
        } else {
            $stuckMinutes = self::DEFAULT_STUCK_MINUTES;
        }

        $model = new FormSubmission;
        $table = $model->getTable();
        if (! $model->getConnection()->getSchemaBuilder()->hasTable($table)) {
            $this->warn("Table [{$table}] does not exist; skipping submission pruning.");

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $cutoff = CarbonImmutable::now('UTC')->subHours($hours)->toDateTimeString();

        if ($dryRun) {
            $wouldDelete = $this->expiredTransientQuery($cutoff)->count();
            $this->info("[dry-run] Would prune {$wouldDelete} expired transient submission(s) older than {$hours} hour(s).");

            if ($stuckMinutes > 0) {
                $wouldRecover = $this->reconcileStuckSubmissions($model, $config, $stuckMinutes, dryRun: true);
                if ($wouldRecover > 0) {
                    $this->info("[dry-run] Would recover {$wouldRecover} stuck pending/queued submission(s) older than {$stuckMinutes} minute(s).");
                }
            }

            return self::SUCCESS;
        }

        $totalDeleted = 0;

        while (true) {
            $ids = [];
            foreach ($this->expiredTransientQuery($cutoff)->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id') as $id) {
                if (is_string($id) && $id !== '') {
                    $ids[] = $id;
                }
            }

            if ($ids === []) {
                break;
            }

            // Use query-level hard delete so expired transient rows never linger as soft-deleted records.
            $deleted = $this->expiredTransientQuery($cutoff)
                ->whereIn('id', $ids)
                ->toBase()
                ->delete();

            $totalDeleted += $deleted;

            if (count($ids) < self::BATCH_SIZE || $deleted === 0) {
                break;
            }
        }

        $this->info("Pruned {$totalDeleted} expired transient submission(s) older than {$hours} hour(s).");

        if ($stuckMinutes > 0) {
            $recovered = $this->reconcileStuckSubmissions($model, $config, $stuckMinutes, dryRun: false);
            if ($recovered > 0) {
                $this->info("Recovered {$recovered} stuck pending/queued submission(s) older than {$stuckMinutes} minute(s).");
            }
        }

        return self::SUCCESS;
    }

    /**
     * @return Builder<FormSubmission>
     */
    private function expiredTransientQuery(string $cutoff): Builder
    {
        return FormSubmission::query()
            ->withTransient()
            ->withoutTenantScope()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->where('transient', true)
            ->where('submitted_at', '<=', $cutoff);
    }

    /**
     * Safely reconcile stuck `pending`/`queued` submissions with `form_deferred_submissions`
     * without racing active undo windows or in-flight queue workers.
     */
    private function reconcileStuckSubmissions(
        FormSubmission $model,
        ConfigRepository $config,
        int $stuckMinutes,
        bool $dryRun,
    ): int {
        $connection = $model->getConnection();

        $rawDeferredTable = $config->get('form-builder.deferred_submissions.table', 'form_deferred_submissions');
        $deferredTable = is_string($rawDeferredTable) && trim($rawDeferredTable) !== ''
            ? trim($rawDeferredTable)
            : 'form_deferred_submissions';

        if (! $connection->getSchemaBuilder()->hasTable($deferredTable)) {
            return 0;
        }

        $now = CarbonImmutable::now('UTC');
        $clockSkewMs = $this->resolveClockSkewMs($config);
        $cutoff = $now
            ->subMinutes($stuckMinutes)
            ->subMilliseconds($clockSkewMs)
            ->toDateTimeString();
        $nowString = $now->toDateTimeString();
        $submissionsTable = $model->getTable();
        $coordinator = $this->resolveUndoSendCoordinator($deferredTable);
        $recovered = 0;
        $lastId = '';

        while (true) {
            $batchQuery = $this->stuckSubmissionsQuery($cutoff)
                ->orderBy('id')
                ->limit(self::BATCH_SIZE);

            if ($lastId !== '') {
                $batchQuery->where('id', '>', $lastId);
            }

            $candidates = $batchQuery->get([
                'id',
                'tenant_id',
                'form_key',
                'processing_status',
                'idempotency_key',
                'meta',
                'release_at',
                'submitted_at',
            ]);

            if ($candidates->isEmpty()) {
                break;
            }

            $prefetched = $this->prefetchDeferredRows($connection, $deferredTable, array_values($candidates->all()));

            foreach ($candidates as $submission) {
                $lastId = $submission->id;
                $deferred = $this->resolvePrefetchedDeferredRow($prefetched, $submission);
                $update = $this->resolveRecoveryUpdate($submission, $deferred, $coordinator, $now, $nowString);
                if ($update === null) {
                    continue;
                }

                if ($dryRun) {
                    $recovered++;

                    continue;
                }

                $query = $connection->table($submissionsTable)
                    ->where('id', $submission->id)
                    ->whereIn('processing_status', ['pending', 'queued']);

                $normalizedTenant = TenantContext::normalize($submission->tenant_id);
                if ($normalizedTenant === null) {
                    $query->whereNull('tenant_id');
                } else {
                    $query->where('tenant_id', $normalizedTenant);
                }

                if ($query->update($update) === 1) {
                    $recovered++;
                    $deferredId = $deferred !== null && property_exists($deferred, 'id') && is_string($deferred->id)
                        ? $deferred->id
                        : null;
                    try {
                        if ($this->laravel->bound('log')) {
                            Log::warning('form_builder.submissions.stuck_recovered', [
                                'submission_id' => $submission->id,
                                'form_key' => $submission->form_key,
                                'new_status' => $update['processing_status'],
                                'deferred_id' => $deferredId,
                            ]);
                        }
                    } catch (Throwable) {
                        // Logging failures must not halt stuck recovery.
                    }
                }
            }

            if ($candidates->count() < self::BATCH_SIZE) {
                break;
            }
        }

        return $recovered;
    }

    /**
     * @return Builder<FormSubmission>
     */
    private function stuckSubmissionsQuery(string $cutoff): Builder
    {
        return FormSubmission::query()
            ->withoutTenantScope()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->whereIn('processing_status', ['pending', 'queued'])
            ->where(static function (Builder $query) use ($cutoff): void {
                $query->where(static function (Builder $withRelease) use ($cutoff): void {
                    $withRelease->whereNotNull('release_at')
                        ->where('release_at', '<=', $cutoff);
                })->orWhere(static function (Builder $withoutRelease) use ($cutoff): void {
                    $withoutRelease->whereNull('release_at')
                        ->where('submitted_at', '<=', $cutoff);
                });
            });
    }

    /**
     * Prefetch backing deferred rows for a batch via whereIn to eliminate per-row N+1 lookups.
     *
     * @param  list<FormSubmission>  $submissions
     * @return array{byId: array<string, object>, byHash: array<string, object>}
     */
    private function prefetchDeferredRows(
        Connection $connection,
        string $deferredTable,
        array $submissions,
    ): array {
        $ids = [];
        $hashes = [];

        foreach ($submissions as $submission) {
            $meta = is_array($submission->meta) ? $submission->meta : [];
            $deferredId = isset($meta['deferred_submission_id']) && is_string($meta['deferred_submission_id']) && Str::isUuid($meta['deferred_submission_id'])
                ? $meta['deferred_submission_id']
                : null;

            if ($deferredId !== null) {
                $ids[$deferredId] = $deferredId;

                continue;
            }

            $idempotencyKey = is_string($submission->idempotency_key) && $submission->idempotency_key !== ''
                ? $submission->idempotency_key
                : null;
            if ($idempotencyKey !== null) {
                $hash = DeferredSubmissionStore::computeIdempotencyHash(
                    TenantContext::normalize($submission->tenant_id),
                    $submission->form_key,
                    $idempotencyKey,
                );
                $hashes[$hash] = $hash;
            }
        }

        $byId = [];
        if ($ids !== []) {
            $rows = $connection->table($deferredTable)
                ->whereIn('id', array_values($ids))
                ->get(['id', 'tenant_id', 'form_key', 'idempotency_hash', 'status', 'scheduled_for', 'completed_at']);

            foreach ($rows as $row) {
                if (property_exists($row, 'id') && is_string($row->id)) {
                    $rowTenant = TenantContext::normalize(property_exists($row, 'tenant_id') && is_string($row->tenant_id) ? $row->tenant_id : null);
                    $rowForm = property_exists($row, 'form_key') && is_string($row->form_key) ? $row->form_key : '';
                    $byId[($rowTenant ?? '').'|'.$rowForm.'|'.$row->id] = $row;
                }
            }
        }

        $byHash = [];
        if ($hashes !== []) {
            $rows = $connection->table($deferredTable)
                ->whereIn('idempotency_hash', array_values($hashes))
                ->get(['id', 'tenant_id', 'form_key', 'idempotency_hash', 'status', 'scheduled_for', 'completed_at']);

            foreach ($rows as $row) {
                if (property_exists($row, 'idempotency_hash') && is_string($row->idempotency_hash)) {
                    $rowTenant = TenantContext::normalize(property_exists($row, 'tenant_id') && is_string($row->tenant_id) ? $row->tenant_id : null);
                    $rowForm = property_exists($row, 'form_key') && is_string($row->form_key) ? $row->form_key : '';
                    $byHash[($rowTenant ?? '').'|'.$rowForm.'|'.$row->idempotency_hash] = $row;
                }
            }
        }

        return ['byId' => $byId, 'byHash' => $byHash];
    }

    /**
     * @param  array{byId: array<string, object>, byHash: array<string, object>}  $prefetched
     */
    private function resolvePrefetchedDeferredRow(array $prefetched, FormSubmission $submission): ?object
    {
        $normalizedTenant = TenantContext::normalize($submission->tenant_id);
        $scopePrefix = ($normalizedTenant ?? '').'|'.$submission->form_key.'|';
        $meta = is_array($submission->meta) ? $submission->meta : [];
        $deferredId = isset($meta['deferred_submission_id']) && is_string($meta['deferred_submission_id']) && Str::isUuid($meta['deferred_submission_id'])
            ? $meta['deferred_submission_id']
            : null;

        if ($deferredId !== null) {
            return $prefetched['byId'][$scopePrefix.$deferredId] ?? null;
        }

        $idempotencyKey = is_string($submission->idempotency_key) && $submission->idempotency_key !== ''
            ? $submission->idempotency_key
            : null;
        if ($idempotencyKey === null) {
            return null;
        }

        $hash = DeferredSubmissionStore::computeIdempotencyHash(
            $normalizedTenant,
            $submission->form_key,
            $idempotencyKey,
        );

        return $prefetched['byHash'][$scopePrefix.$hash] ?? null;
    }

    /**
     * Determine the safe CAS update payload for a stuck submission given its deferred row, or null to skip.
     *
     * @return array<string, mixed>|null
     */
    private function resolveRecoveryUpdate(
        FormSubmission $submission,
        ?object $deferred,
        UndoSendCoordinator $coordinator,
        CarbonImmutable $now,
        string $nowString,
    ): ?array {
        if ($deferred === null) {
            // No backing deferred row exists after the stuck threshold; mark failed rather than deleting user data.
            return [
                'processing_status' => 'failed',
                'updated_at' => $nowString,
            ];
        }

        $status = property_exists($deferred, 'status') && is_string($deferred->status)
            ? strtolower(trim($deferred->status))
            : '';

        if ($status === 'cancelled') {
            $meta = is_array($submission->meta) ? $submission->meta : [];
            $idempotencyKey = is_string($submission->idempotency_key) ? $submission->idempotency_key : '';
            if ($idempotencyKey !== '') {
                $meta[UndoSendCoordinator::CANCELLED_IDEMPOTENCY_HASH_META_KEY] = $coordinator->computeCancelledIdempotencyHash(
                    $submission,
                    $idempotencyKey,
                );
            }

            return [
                'processing_status' => 'cancelled',
                'payload' => null,
                'display_snapshot' => null,
                'index_data' => null,
                'search_text' => null,
                'guest_email' => null,
                'guest_email_hash' => null,
                'idempotency_key' => null,
                'meta' => json_encode($meta, JSON_THROW_ON_ERROR),
                'updated_at' => $nowString,
            ];
        }

        if ($status === 'completed') {
            $completedAt = property_exists($deferred, 'completed_at') && is_string($deferred->completed_at) && $deferred->completed_at !== ''
                ? $deferred->completed_at
                : $nowString;

            return [
                'processing_status' => 'completed',
                'processed_at' => $completedAt,
                'updated_at' => $nowString,
            ];
        }

        if ($status === 'failed') {
            return [
                'processing_status' => 'failed',
                'updated_at' => $nowString,
            ];
        }

        if ($status === 'processing') {
            return null;
        }

        // Still queued/pending/scheduled: leave untouched if scheduled for the future.
        if (property_exists($deferred, 'scheduled_for') && is_string($deferred->scheduled_for) && $deferred->scheduled_for !== '') {
            try {
                if (CarbonImmutable::parse($deferred->scheduled_for, 'UTC')->greaterThan($now)) {
                    return null;
                }
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function resolveUndoSendCoordinator(string $deferredTable): UndoSendCoordinator
    {
        if ($this->laravel->bound(UndoSendCoordinator::class)) {
            return $this->laravel->make(UndoSendCoordinator::class);
        }

        $store = $this->laravel->bound(DeferredSubmissionStore::class)
            ? $this->laravel->make(DeferredSubmissionStore::class)
            : new DeferredSubmissionStore(db: $this->laravel->make('db'), table: $deferredTable);

        return new UndoSendCoordinator(deferredStore: $store, container: $this->laravel);
    }

    private function resolveClockSkewMs(ConfigRepository $config): int
    {
        if ($this->laravel->bound(UndoSendCoordinator::class)) {
            return $this->laravel->make(UndoSendCoordinator::class)->resolveClockSkewMs();
        }

        $raw = $config->get('form-builder.undo_send.clock_skew_ms', UndoSendCoordinator::DEFAULT_CLOCK_SKEW_MS);

        return max(0, is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : UndoSendCoordinator::DEFAULT_CLOCK_SKEW_MS));
    }
}
