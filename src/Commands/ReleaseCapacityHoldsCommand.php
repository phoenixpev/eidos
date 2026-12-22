<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Capacity\CapacityService;
use Illuminate\Console\Command;

final class ReleaseCapacityHoldsCommand extends Command
{
    protected $signature = 'form-builder:release-capacity-holds';

    protected $description = 'Release expired soft capacity holds and update pool availability counters';

    public function handle(CapacityService $capacity): int
    {
        $released = $capacity->releaseExpiredHolds();
        $this->info("Released {$released} expired capacity hold(s).");

        return self::SUCCESS;
    }
}
