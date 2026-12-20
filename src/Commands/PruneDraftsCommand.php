<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class PruneDraftsCommand extends Command
{
    protected $signature = 'form-builder:prune-drafts
        {--driver= : Prune only the specified draft/autosave driver}';

    protected $description = 'Prune expired Eidos form drafts and autosaves';

    public function handle(DraftManager $drafts, AutosaveManager $autosaves): int
    {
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

        return self::SUCCESS;
    }
}
