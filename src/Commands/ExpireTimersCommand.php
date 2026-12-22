<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Timers\TimerService;
use Illuminate\Console\Command;

final class ExpireTimersCommand extends Command
{
    protected $signature = 'form-builder:expire-timers';

    protected $description = 'Expire overdue timed form and step sessions past their grace period';

    public function handle(TimerService $timers): int
    {
        $expired = $timers->expireOverdueTimers();
        $this->info("Expired {$expired} overdue timer session(s).");

        return self::SUCCESS;
    }
}
