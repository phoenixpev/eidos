<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Payments\PaymentService;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;

final class ReconcilePaymentsCommand extends Command
{
    protected $signature = 'form-builder:reconcile-payments
        {--minutes= : Override orphan threshold in minutes}
        {--action= : Override orphan action (event or refund)}
        {--tenant= : Scope reconciliation to a single tenant ID}
        {--dry-run : Report matching payments without mutating records or calling gateways}
        {--max-batches= : Maximum number of 100-row batches to process per phase}';

    protected $description = 'Detect orphaned accepted payments and re-sync stale creating intents';

    public function handle(PaymentService $paymentService): int
    {
        $rawMinutes = $this->option('minutes');
        $minutes = null;
        if ($rawMinutes !== null && $rawMinutes !== '') {
            $parsed = is_int($rawMinutes)
                ? ($rawMinutes >= 1 ? $rawMinutes : false)
                : (is_string($rawMinutes) ? filter_var($rawMinutes, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);
            if ($parsed === false) {
                $this->error('The --minutes option must be a positive integer.');

                return self::FAILURE;
            }
            $minutes = $parsed;
        }

        $rawAction = $this->option('action');
        $action = null;
        if ($rawAction !== null && $rawAction !== '') {
            if (! is_string($rawAction) || ! in_array($rawAction, ['event', 'refund'], true)) {
                $this->error('The --action option must be either "event" or "refund".');

                return self::FAILURE;
            }
            $action = $rawAction;
        }

        $rawMaxBatches = $this->option('max-batches');
        $maxBatches = null;
        if ($rawMaxBatches !== null && $rawMaxBatches !== '') {
            $parsedBatches = is_int($rawMaxBatches)
                ? ($rawMaxBatches >= 1 ? $rawMaxBatches : false)
                : (is_string($rawMaxBatches) ? filter_var($rawMaxBatches, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);
            if ($parsedBatches === false) {
                $this->error('The --max-batches option must be a positive integer.');

                return self::FAILURE;
            }
            $maxBatches = $parsedBatches;
        }

        $dryRun = (bool) $this->option('dry-run');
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

        $summary = $paymentService->reconcile($minutes, $action, $tenantId, $dryRun, $maxBatches);
        $prefix = $dryRun ? '[Dry run] Reconciled payments' : 'Reconciled payments';
        $this->info("{$prefix}: {$summary['orphans']} orphan(s), {$summary['refunded']} refunded, {$summary['synced']} synced, {$summary['failed']} failed.");

        return $summary['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
