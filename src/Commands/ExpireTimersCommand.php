<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Timers\TimerService;
use Illuminate\Console\Command;

final class ExpireTimersCommand extends Command
{
    protected $signature = 'form-builder:expire-timers
        {--tenant= : Only expire overdue timers belonging to this tenant ID}';

    protected $description = 'Expire overdue timed form and step sessions past their grace period';

    public function handle(TimerService $timers): int
    {
        $tenantId = null;
        $rawTenant = $this->option('tenant');
        if (is_string($rawTenant) && trim($rawTenant) !== '') {
            try {
                $tenantId = TenantContext::normalize($rawTenant);
            } catch (InvalidTenantContextException) {
                $this->error("Invalid --tenant identifier [{$rawTenant}].");

                return self::FAILURE;
            }
        }

        $expired = $timers->expireOverdueTimers(tenantId: $tenantId);
        $this->info("Expired {$expired} overdue timer session(s).");

        return self::SUCCESS;
    }
}
