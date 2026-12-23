<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Capacity\CapacityService;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;

final class ReleaseCapacityHoldsCommand extends Command
{
    protected $signature = 'form-builder:release-capacity-holds
        {--tenant= : Only release expired capacity holds belonging to this tenant ID}';

    protected $description = 'Release expired soft capacity holds and update pool availability counters';

    public function handle(CapacityService $capacity): int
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

        $released = $capacity->releaseExpiredHolds(tenantId: $tenantId);
        $this->info("Released {$released} expired capacity hold(s).");

        return self::SUCCESS;
    }
}
