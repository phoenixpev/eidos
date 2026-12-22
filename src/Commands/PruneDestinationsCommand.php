<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Destinations\DeliveryStatus;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Destinations\Models\FormWebhookDeliveryAttempt;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Log;

final class PruneDestinationsCommand extends Command
{
    private const BATCH_SIZE = 500;

    protected $signature = 'form-builder:destinations:prune
        {--days= : Delete terminal deliveries older than this many days}
        {--tenant= : Optional tenant identifier; when passed without --days, deletes all destination rows for that tenant}
        {--dry-run : Report how many rows would be deleted without modifying the database}';

    protected $description = 'Prune expired destination deliveries, attempts, or all rows for a removed tenant';

    public function handle(ConfigRepository $config): int
    {
        $rawTenant = $this->option('tenant');
        $tenantId = is_string($rawTenant) && trim($rawTenant) !== '' ? TenantContext::normalize($rawTenant) : null;
        $rawDays = $this->option('days');
        $dryRun = (bool) $this->option('dry-run');

        // Tenant teardown mode: `--tenant=` without `--days=` removes all destination rows for the tenant.
        if ($tenantId !== null && ($rawDays === null || $rawDays === '')) {
            return $this->pruneEntireTenant($tenantId, $dryRun);
        }

        $deliveryModel = new FormWebhookDelivery;
        if (! $deliveryModel->getConnection()->getSchemaBuilder()->hasTable($deliveryModel->getTable())) {
            $this->warn("Table [{$deliveryModel->getTable()}] does not exist; skipping destination pruning.");

            return self::SUCCESS;
        }

        if ($rawDays !== null && $rawDays !== '') {
            $validated = is_string($rawDays)
                ? filter_var($rawDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;

            if ($validated === false) {
                $this->error('The --days option must be a positive integer.');

                return self::FAILURE;
            }

            $days = $validated;
        } else {
            $configured = $config->get('form-builder.integrations.log.retention_days', 30);
            $days = is_numeric($configured) && (int) $configured >= 1 ? (int) $configured : 30;
        }

        $cutoff = CarbonImmutable::now('UTC')->subDays($days);
        $terminalStatuses = [
            DeliveryStatus::Succeeded->value,
            DeliveryStatus::Failed->value,
            DeliveryStatus::Suppressed->value,
            DeliveryStatus::Cancelled->value,
        ];

        $query = FormWebhookDelivery::query()
            ->whereIn('status', $terminalStatuses)
            ->where('created_at', '<=', $cutoff);

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        if ($dryRun) {
            $count = $query->count();
            $this->info("[dry-run] Would prune {$count} destination delivery(ies) older than {$days} day(s).");

            return self::SUCCESS;
        }

        $attemptsTableExists = (new FormWebhookDeliveryAttempt)
            ->getConnection()
            ->getSchemaBuilder()
            ->hasTable((new FormWebhookDeliveryAttempt)->getTable());

        $totalDeleted = 0;

        while (true) {
            $ids = [];
            foreach ((clone $query)->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id') as $id) {
                if (is_string($id) && $id !== '') {
                    $ids[] = $id;
                }
            }

            if ($ids === []) {
                break;
            }

            // Explicitly delete child attempt rows so cleanup works even when SQLite FK cascades are disabled.
            if ($attemptsTableExists) {
                FormWebhookDeliveryAttempt::query()->whereIn('delivery_id', $ids)->delete();
            }

            $deleted = FormWebhookDelivery::query()->whereIn('id', $ids)->delete();
            $totalDeleted += $deleted;

            if (count($ids) < self::BATCH_SIZE || $deleted === 0) {
                break;
            }
        }

        $this->info("Pruned {$totalDeleted} destination delivery(ies) older than {$days} day(s).");

        return self::SUCCESS;
    }

    private function pruneEntireTenant(string $tenantId, bool $dryRun): int
    {
        $attemptModel = new FormWebhookDeliveryAttempt;
        $deliveryModel = new FormWebhookDelivery;
        $endpointModel = new FormDestinationEndpoint;
        $connectionModel = new FormDestinationConnection;

        $hasAttempts = $attemptModel->getConnection()->getSchemaBuilder()->hasTable($attemptModel->getTable());
        $hasDeliveries = $deliveryModel->getConnection()->getSchemaBuilder()->hasTable($deliveryModel->getTable());
        $hasEndpoints = $endpointModel->getConnection()->getSchemaBuilder()->hasTable($endpointModel->getTable());
        $hasConnections = $connectionModel->getConnection()->getSchemaBuilder()->hasTable($connectionModel->getTable());

        $attemptsQuery = FormWebhookDeliveryAttempt::query()->where('tenant_id', $tenantId);
        $deliveriesQuery = FormWebhookDelivery::query()->where('tenant_id', $tenantId);
        $endpointsQuery = FormDestinationEndpoint::query()->where('tenant_id', $tenantId);
        $connectionsQuery = FormDestinationConnection::query()->where('tenant_id', $tenantId);

        if ($dryRun) {
            $this->info(sprintf(
                '[dry-run] Would delete %d delivery(ies), %d attempt(s), %d endpoint(s), %d connection(s) for tenant [%s].',
                $hasDeliveries ? $deliveriesQuery->count() : 0,
                $hasAttempts ? $attemptsQuery->count() : 0,
                $hasEndpoints ? $endpointsQuery->count() : 0,
                $hasConnections ? $connectionsQuery->count() : 0,
                $tenantId,
            ));

            return self::SUCCESS;
        }

        $attempts = $hasAttempts ? $attemptsQuery->delete() : 0;
        $deliveries = $hasDeliveries ? $deliveriesQuery->delete() : 0;
        $endpoints = $hasEndpoints ? $endpointsQuery->delete() : 0;
        $connections = $hasConnections ? $connectionsQuery->delete() : 0;

        Log::info('Pruned all destination records for tenant.', [
            'tenant_id' => $tenantId,
            'deliveries' => $deliveries,
            'attempts' => $attempts,
            'endpoints' => $endpoints,
            'connections' => $connections,
        ]);

        $this->info("Deleted {$deliveries} delivery(ies), {$attempts} attempt(s), {$endpoints} endpoint(s), {$connections} connection(s) for tenant [{$tenantId}].");

        return self::SUCCESS;
    }
}
