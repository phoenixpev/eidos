<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Collaboration\DraftHandoffStore;
use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Persistence\PartialSubmissionStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final class PruneDraftsCommand extends Command
{
    protected $signature = 'form-builder:prune-drafts
        {--driver= : Prune only the specified draft/autosave driver}';

    protected $description = 'Prune expired Eidos form drafts, autosaves, handoffs, and partial submissions';

    public function handle(
        DraftManager $drafts,
        AutosaveManager $autosaves,
        DraftHandoffStore $handoffs,
        PartialSubmissionStore $partials,
    ): int {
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
                $this->pruneCollaborationTables($handoffs, $partials);
            }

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

        if (in_array($autosaveDriverName, ['local_storage', 'session_storage'], true)) {
            $this->warn("Default autosave driver [{$autosaveDriverName}] is client-only; server-side autosave pruning was skipped.");
        }

        $this->info("Pruned {$draftPruned} expired draft(s) [driver: {$draftDriverName}] and {$autosavePruned} expired autosave(s) [driver: {$autosaveDriverName}].");
        $this->pruneCollaborationTables($handoffs, $partials);

        return self::SUCCESS;
    }

    private function pruneCollaborationTables(
        DraftHandoffStore $handoffs,
        PartialSubmissionStore $partials,
    ): void {
        $handoffPruned = Schema::hasTable($handoffs->tableName())
            ? $handoffs->pruneExpired()
            : 0;

        $partialPruned = Schema::hasTable($partials->tableName())
            ? $partials->pruneExpired()
            : 0;

        $this->info("Pruned {$handoffPruned} expired draft handoff(s) and {$partialPruned} expired partial submission(s).");
    }
}
