<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Collaboration\DraftHandoffStore;
use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Destinations\Models\FormIdempotencyRecord;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Persistence\DatabaseIdempotencyStore;
use Eidos\Forms\Persistence\PartialSubmissionStore;
use Eidos\Forms\Timers\Models\FormTimedSession;
use Eidos\Forms\Timers\TimerStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

final class PruneDraftsCommand extends Command
{
    protected $signature = 'form-builder:prune-drafts
        {--driver= : Prune only the specified draft/autosave driver}
        {--max-batches=100 : Maximum batches to prune per collaboration table}';

    protected $description = 'Prune expired Eidos form drafts, autosaves, handoffs, and partial submissions';

    public function handle(
        DraftManager $drafts,
        AutosaveManager $autosaves,
        ?DraftHandoffStore $handoffs = null,
        ?PartialSubmissionStore $partials = null,
    ): int {
        $maxBatchesOption = $this->option('max-batches');
        $maxBatches = 100;
        if ($maxBatchesOption !== null && $maxBatchesOption !== '') {
            if (! is_numeric($maxBatchesOption) || (int) $maxBatchesOption < 1) {
                $this->error('The --max-batches option must be a positive integer.');

                return self::FAILURE;
            }

            $maxBatches = (int) $maxBatchesOption;
        }

        if ($handoffs === null && $this->laravel->bound(DraftHandoffStore::class)) {
            $handoffs = $this->laravel->make(DraftHandoffStore::class);
        }

        if ($partials === null && $this->laravel->bound(PartialSubmissionStore::class)) {
            $partials = $this->laravel->make(PartialSubmissionStore::class);
        }

        $driverOption = $this->option('driver');
        $explicitDriver = is_string($driverOption) && trim($driverOption) !== '' ? trim($driverOption) : null;

        $draftPruned = 0;
        $autosavePruned = 0;

        if ($explicitDriver !== null) {
            $draftHandled = false;
            $autosaveHandled = false;

            $draftDriver = null;
            try {
                $resolvedDraftDriver = $drafts->driver($explicitDriver);
                if ($resolvedDraftDriver instanceof DraftDriverContract) {
                    $draftDriver = $resolvedDraftDriver;
                }
            } catch (InvalidArgumentException) {
                $draftDriver = null;
            }

            if ($draftDriver !== null) {
                $draftPruned = $draftDriver->pruneExpired();
                $draftHandled = true;
            }

            $autosaveDriver = null;
            try {
                $resolvedAutosaveDriver = $autosaves->driver($explicitDriver);
                if ($resolvedAutosaveDriver instanceof AutosaveDriverContract) {
                    $autosaveDriver = $resolvedAutosaveDriver;
                }
            } catch (InvalidArgumentException) {
                $autosaveDriver = null;
            }

            if ($autosaveDriver !== null) {
                $autosavePruned = $autosaveDriver->pruneExpired();
                $autosaveHandled = true;
            }

            if (! $draftHandled && ! $autosaveHandled) {
                $this->error("Unsupported draft/autosave driver [{$explicitDriver}].");

                return self::FAILURE;
            }

            $this->info("Pruned {$draftPruned} expired draft(s) and {$autosavePruned} expired autosave(s) for driver [{$explicitDriver}].");

            if ($explicitDriver === 'database') {
                $this->pruneCollaborationTables($handoffs, $partials, $maxBatches);
            }

            $this->pruneIdempotencyRecords($maxBatches);
            $this->pruneTimedSessions($maxBatches);

            return self::SUCCESS;
        }

        $draftDriverName = $drafts->getDefaultDriver();
        $autosaveDriverName = $autosaves->getDefaultDriver();

        /** @var DraftDriverContract $draftDriver */
        $draftDriver = $drafts->driver($draftDriverName);
        $draftPruned = $draftDriver->pruneExpired();

        /** @var AutosaveDriverContract $autosaveDriver */
        $autosaveDriver = $autosaves->driver($autosaveDriverName);
        $autosavePruned = $autosaveDriver->pruneExpired();

        if (in_array($autosaveDriverName, ['local_storage', 'session_storage', 'indexed_db'], true)) {
            $this->warn("Default autosave driver [{$autosaveDriverName}] is client-only; server-side autosave pruning was skipped.");
        }

        $this->info("Pruned {$draftPruned} expired draft(s) [driver: {$draftDriverName}] and {$autosavePruned} expired autosave(s) [driver: {$autosaveDriverName}].");
        $this->pruneCollaborationTables($handoffs, $partials, $maxBatches);
        $this->pruneIdempotencyRecords($maxBatches);
        $this->pruneTimedSessions($maxBatches);

        return self::SUCCESS;
    }

    private function pruneCollaborationTables(
        ?DraftHandoffStore $handoffs,
        ?PartialSubmissionStore $partials,
        int $maxBatches,
    ): void {
        $handoffPruned = 0;
        if ($handoffs !== null) {
            try {
                $handoffPruned = $handoffs->hasTable()
                    ? $handoffs->pruneExpired($maxBatches)
                    : 0;
            } catch (Throwable $exception) {
                $this->warn('Skipped draft handoff pruning: '.$exception->getMessage());
            }
        }

        $partialPruned = 0;
        if ($partials !== null) {
            try {
                $partialPruned = $partials->hasTable()
                    ? $partials->pruneExpired($maxBatches)
                    : 0;
            } catch (Throwable $exception) {
                $this->warn('Skipped partial submission pruning: '.$exception->getMessage());
            }
        }

        $this->info("Pruned {$handoffPruned} expired draft handoff(s) and {$partialPruned} expired partial submission(s).");
    }

    private function pruneIdempotencyRecords(int $maxBatches): void
    {
        $idempotencyPruned = 0;
        try {
            $idempotencyTable = FormIdempotencyRecord::configuredTable();
            if (Schema::hasTable($idempotencyTable)) {
                $idempotencyPruned = (new DatabaseIdempotencyStore)->pruneExpired(maxBatches: $maxBatches);
            }
        } catch (Throwable $exception) {
            $this->warn('Skipped idempotency record pruning: '.$exception->getMessage());
        }

        $this->info("Pruned {$idempotencyPruned} expired idempotency record(s).");
    }

    private function pruneTimedSessions(int $maxBatches): void
    {
        $timedPruned = 0;
        try {
            $table = FormTimedSession::configuredTable();
            if (Schema::hasTable($table)) {
                $rawTtl = config('form-builder.drafts.ttl_days', 30);
                $ttlDays = is_int($rawTtl) && $rawTtl >= 0
                    ? $rawTtl
                    : (is_numeric($rawTtl) && (int) $rawTtl >= 0 ? (int) $rawTtl : 30);
                $cutoff = CarbonImmutable::now('UTC')->subDays($ttlDays)->toDateTimeString();

                for ($batch = 0; $batch < $maxBatches; $batch++) {
                    $ids = DB::table($table)
                        ->where('status', '!=', TimerStatus::Running->value)
                        ->where('updated_at', '<=', $cutoff)
                        ->orderBy('id')
                        ->limit(500)
                        ->pluck('id')
                        ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
                        ->values()
                        ->all();

                    if ($ids === []) {
                        break;
                    }

                    $timedPruned += DB::table($table)->whereIn('id', $ids)->delete();
                }
            }
        } catch (Throwable $exception) {
            $this->warn('Skipped timed session pruning: '.$exception->getMessage());
        }

        $this->info("Pruned {$timedPruned} expired timed session(s).");
    }
}
