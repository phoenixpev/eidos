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

            try {
                /** @var DraftDriverContract $draftDriver */
                $draftDriver = $drafts->driver($explicitDriver);
                $draftPruned = $draftDriver->pruneExpired();
                $draftHandled = true;
            } catch (InvalidArgumentException) {
                $draftHandled = false;
            }

            try {
                /** @var AutosaveDriverContract $autosaveDriver */
                $autosaveDriver = $autosaves->driver($explicitDriver);
                $autosavePruned = $autosaveDriver->pruneExpired();
                $autosaveHandled = true;
            } catch (InvalidArgumentException) {
                $autosaveHandled = false;
            }

            if (! $draftHandled && ! $autosaveHandled) {
                $this->error("Unsupported draft/autosave driver [{$explicitDriver}].");

                return self::FAILURE;
            }

            $this->info("Pruned {$draftPruned} expired draft(s) and {$autosavePruned} expired autosave(s) for driver [{$explicitDriver}].");

            return self::SUCCESS;
        }

        /** @var DraftDriverContract $draftDriver */
        $draftDriver = $drafts->driver($drafts->getDefaultDriver());
        $draftPruned = $draftDriver->pruneExpired();

        /** @var AutosaveDriverContract $autosaveDriver */
        $autosaveDriver = $autosaves->driver($autosaves->getDefaultDriver());
        $autosavePruned = $autosaveDriver->pruneExpired();

        $this->info("Pruned {$draftPruned} expired draft(s) and {$autosavePruned} expired autosave(s).");

        return self::SUCCESS;
    }
}
