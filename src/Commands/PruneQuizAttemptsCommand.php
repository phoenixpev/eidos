<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Quiz\QuizService;
use Illuminate\Console\Command;

final class PruneQuizAttemptsCommand extends Command
{
    protected $signature = 'form-builder:prune-quiz-attempts
        {--hours= : Mark in-progress quiz attempts older than this many hours as abandoned}';

    protected $description = 'Mark stale in-progress quiz attempts as abandoned';

    public function handle(QuizService $quiz): int
    {
        $rawHours = $this->option('hours');
        $hours = null;

        if ($rawHours !== null && $rawHours !== '') {
            $validated = is_int($rawHours)
                ? ($rawHours >= 1 ? $rawHours : false)
                : (is_string($rawHours) ? filter_var($rawHours, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);

            if ($validated === false) {
                $this->error('The --hours option must be a positive integer.');

                return self::FAILURE;
            }

            $hours = $validated;
        }

        $pruned = $quiz->pruneAbandoned($hours);
        $this->info("Marked {$pruned} stale quiz attempt(s) as abandoned.");

        return self::SUCCESS;
    }
}
