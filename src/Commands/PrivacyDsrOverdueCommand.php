<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Privacy\Dsr\DsrService;
use Illuminate\Console\Command;

final class PrivacyDsrOverdueCommand extends Command
{
    protected $signature = 'form-builder:privacy:dsr-overdue
        {--tenant= : Restrict overdue check to a single tenant ID}';

    protected $description = 'Find overdue open DSR requests and dispatch DataSubjectRequestOverdue events';

    public function handle(DsrService $dsr): int
    {
        $rawTenant = $this->option('tenant');
        $tenant = is_string($rawTenant) && trim($rawTenant) !== '' ? trim($rawTenant) : null;

        $overdue = $dsr->flagOverdue($tenant);

        $this->info("Dispatched overdue notifications for {$overdue->count()} DSR request(s).");

        return self::SUCCESS;
    }
}
