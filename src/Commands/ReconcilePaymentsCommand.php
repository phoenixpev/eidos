<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Payments\PaymentService;
use Illuminate\Console\Command;

final class ReconcilePaymentsCommand extends Command
{
    protected $signature = 'form-builder:reconcile-payments
        {--minutes= : Override orphan threshold in minutes}
        {--action= : Override orphan action (event or refund)}
        {--tenant= : Scope reconciliation to a single tenant ID}';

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

        $rawTenant = $this->option('tenant');
        $tenantId = is_string($rawTenant) && trim($rawTenant) !== '' ? trim($rawTenant) : null;

        $summary = $paymentService->reconcile($minutes, $action, $tenantId);
        $this->info("Reconciled payments: {$summary['orphans']} orphan(s), {$summary['refunded']} refunded, {$summary['synced']} synced.");

        return self::SUCCESS;
    }
}
