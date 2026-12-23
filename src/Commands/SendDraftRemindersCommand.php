<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Reminders\DraftReminderPlanner;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class SendDraftRemindersCommand extends Command
{
    protected $signature = 'form-builder:send-draft-reminders
        {--tenant= : Only process drafts belonging to this tenant ID}
        {--max= : Maximum number of reminders to process in this run}
        {--dry-run : Report how many reminders would be sent without sending}';

    protected $description = 'Send scheduled reminders for abandoned Eidos database drafts';

    public function handle(DraftReminderPlanner $planner, ConfigRepository $config): int
    {
        if ($config->get('form-builder.reminders.enabled', false) !== true) {
            $this->warn('Form builder draft reminders are disabled (form-builder.reminders.enabled is false).');

            return self::SUCCESS;
        }

        $tenantFilter = null;
        $rawTenant = $this->option('tenant');
        if (is_string($rawTenant) && trim($rawTenant) !== '') {
            try {
                $tenantFilter = TenantContext::normalize($rawTenant);
            } catch (InvalidTenantContextException) {
                $this->error("Invalid --tenant identifier [{$rawTenant}].");

                return self::FAILURE;
            }
        }

        $maxPerRun = null;
        $rawMax = $this->option('max');
        if ($rawMax !== null && $rawMax !== '') {
            $maxStr = is_int($rawMax) ? (string) $rawMax : (is_string($rawMax) ? trim($rawMax) : '');
            if ($maxStr === '' || ! ctype_digit($maxStr) || (int) $maxStr < 1) {
                $this->error('The --max option must be a positive integer.');

                return self::FAILURE;
            }
            $maxPerRun = (int) $maxStr;
        }

        $dryRun = (bool) $this->option('dry-run');
        $stats = $planner->run(
            tenantFilter: $tenantFilter,
            maxPerRun: $maxPerRun,
            dryRun: $dryRun,
        );

        $prefix = $dryRun ? '[dry-run] ' : '';
        $summary = "{$prefix}Processed {$stats['tenants']} tenant(s): {$stats['sent']} sent, {$stats['skipped']} skipped, {$stats['deferred']} deferred (quiet hours), {$stats['failed']} failed.";

        if ($stats['failed'] > 0) {
            $this->error($summary);

            return self::FAILURE;
        }

        $this->info($summary);

        return self::SUCCESS;
    }
}
