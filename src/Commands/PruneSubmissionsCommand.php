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
        if (! $connection instanceof Connection) {
            return 0;
        }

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
        $recovered = 0;

        $candidates = $this->stuckSubmissionsQuery($cutoff)
            ->orderBy('id')
            ->limit(self::BATCH_SIZE)
            ->get(['id', 'tenant_id', 'form_key', 'processing_status', 'idempotency_key', 'meta', 'release_at', 'submitted_at']);

        foreach ($candidates as $submission) {
            $deferred = $this->findMatchingDeferredRow($connection, $deferredTable, $submission);
            $update = $this->resolveRecoveryUpdate($deferred, $now, $nowString);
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

    private function findMatchingDeferredRow(
        Connection $connection,
        string $deferredTable,
        FormSubmission $submission,
    ): ?object {
        $meta = is_array($submission->meta) ? $submission->meta : [];
        $deferredId = isset($meta['deferred_submission_id']) && is_string($meta['deferred_submission_id']) && Str::isUuid($meta['deferred_submission_id'])
            ? $meta['deferred_submission_id']
            : null;
        $idempotencyKey = is_string($submission->idempotency_key) && $submission->idempotency_key !== ''
            ? $submission->idempotency_key
            : null;

        if ($deferredId === null && $idempotencyKey === null) {
            return null;
        }

        $query = $connection->table($deferredTable)
            ->where('form_key', $submission->form_key);

        $normalizedTenant = TenantContext::normalize($submission->tenant_id);
        if ($normalizedTenant === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenant);
        }

        if ($deferredId !== null) {
            $query->where('id', $deferredId);
        } else {
            $hash = DeferredSubmissionStore::computeIdempotencyHash(
                $normalizedTenant,
                $submission->form_key,
                $idempotencyKey,
            );
            $query->where('idempotency_hash', $hash);
        }

        return $query->first(['id', 'status', 'scheduled_for', 'completed_at']);
    }

    /**
     * Determine the safe CAS update payload for a stuck submission given its deferred row, or null to skip.
     *
     * @return array<string, mixed>|null
     */
    private function resolveRecoveryUpdate(?object $deferred, CarbonImmutable $now, string $nowString): ?array
    {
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
            return [
                'processing_status' => 'cancelled',
                'payload' => null,
                'idempotency_key' => null,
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

    private function resolveClockSkewMs(ConfigRepository $config): int
    {
        if ($this->laravel->bound(UndoSendCoordinator::class)) {
            $coordinator = $this->laravel->make(UndoSendCoordinator::class);
            if ($coordinator instanceof UndoSendCoordinator) {
                return $coordinator->resolveClockSkewMs();
            }
        }

        $raw = $config->get('form-builder.undo_send.clock_skew_ms', UndoSendCoordinator::DEFAULT_CLOCK_SKEW_MS);

        return max(0, is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : UndoSendCoordinator::DEFAULT_CLOCK_SKEW_MS));
    }
}
