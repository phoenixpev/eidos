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
            $validatedHours = is_int($rawHours)
                ? ($rawHours >= 1 ? $rawHours : false)
                : (is_string($rawHours) ? filter_var($rawHours, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);

            if ($validatedHours === false) {
                $this->error('The --hours option must be a positive integer.');

                return self::FAILURE;
            }

            $hours = $validatedHours;
        }

        $deleted = $uploads->pruneExpired($hours);
        $this->info("Pruned {$deleted} expired temporary upload(s).");

        return self::SUCCESS;
    }
}
