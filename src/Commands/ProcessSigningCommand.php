<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Signing\EnvelopeService;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class ProcessSigningCommand extends Command
{
    protected $signature = 'form-builder:process-signing
        {--tenant= : Only process signing envelopes belonging to this tenant ID}
        {--max=1000 : Maximum number of signer reminders to send per run}';

    protected $description = 'Expire overdue signing envelopes and send due signer reminders';

    public function handle(EnvelopeService $envelopes, ConfigRepository $config): int
    {
        if ($config->get('form-builder.signing.enabled', false) !== true) {
            $this->warn('Form builder e-signing is disabled (form-builder.signing.enabled is false).');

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

        $maxRaw = $this->option('max');
        $maxStr = is_int($maxRaw) ? (string) $maxRaw : (is_string($maxRaw) ? trim($maxRaw) : '');
        if ($maxStr === '' || ! ctype_digit($maxStr) || (int) $maxStr < 1) {
            $this->error('The --max option must be a positive integer.');

            return self::FAILURE;
        }

        $stats = $envelopes->processDue(
            maxReminders: (int) $maxStr,
            tenantFilter: $tenantFilter,
        );

        $this->info("Processed signing envelopes: {$stats['expired']} expired, {$stats['reminded']} reminded.");

        return self::SUCCESS;
    }
}
