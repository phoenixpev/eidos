<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Persistence\TempUploadStore;
use Illuminate\Console\Command;

final class PruneUploadsCommand extends Command
{
    protected $signature = 'form-builder:prune-uploads
        {--hours= : Delete temporary uploads older than this many hours}';

    protected $description = 'Prune expired temporary Eidos form uploads';

    public function handle(TempUploadStore $uploads): int
    {
        $rawHours = $this->option('hours');
        $hours = null;

        if ($rawHours !== null && $rawHours !== '') {
            if (! is_numeric($rawHours) || (int) $rawHours < 1) {
                $this->error('The --hours option must be a positive integer.');

                return self::FAILURE;
            }

            $hours = (int) $rawHours;
        }

        $deleted = $uploads->pruneExpired($hours);
        $this->info("Pruned {$deleted} expired temporary upload(s).");

        return self::SUCCESS;
    }
}
