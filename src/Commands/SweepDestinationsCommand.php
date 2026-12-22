<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Destinations\DeliveryStatus;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Jobs\DeliverDestinationJob;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Builder;

final class SweepDestinationsCommand extends Command
{
    private const BATCH_SIZE = 200;

    protected $signature = 'form-builder:destinations:sweep';

    protected $description = 'Clear expired rotated secrets, recover stale in-flight deliveries, and re-dispatch lost jobs';

    public function handle(ConfigRepository $config): int
    {
        $now = CarbonImmutable::now('UTC');
        $clearedSecrets = 0;
        $resetStuck = 0;
        $redispatched = 0;

        $endpointModel = new FormDestinationEndpoint;
        if ($endpointModel->getConnection()->getSchemaBuilder()->hasTable($endpointModel->getTable())) {
            $clearedSecrets = (int) FormDestinationEndpoint::query()
                ->whereNotNull('previous_secret_expires_at')
                ->where('previous_secret_expires_at', '<=', $now)
                ->update([
                    'previous_secret' => null,
                    'previous_secret_expires_at' => null,
                ]);
        }

        $deliveryModel = new FormWebhookDelivery;
        if (! $deliveryModel->getConnection()->getSchemaBuilder()->hasTable($deliveryModel->getTable())) {
            $this->info("Cleared {$clearedSecrets} expired previous secret(s).");

            return self::SUCCESS;
        }

        $timeoutRaw = $config->get('form-builder.integrations.webhooks.timeout_seconds', 10);
        $timeoutSeconds = is_numeric($timeoutRaw) && (int) $timeoutRaw >= 1 ? (int) $timeoutRaw : 10;
        $staleThreshold = $now->subSeconds($timeoutSeconds + 120);

        $stuckIds = FormWebhookDelivery::query()
            ->where('status', DeliveryStatus::InFlight->value)
            ->where('last_attempt_at', '<=', $staleThreshold)
            ->orderBy('id')
            ->limit(self::BATCH_SIZE)
            ->pluck('id');

        foreach ($stuckIds as $id) {
            if (! is_string($id) || $id === '') {
                continue;
            }

            $updated = FormWebhookDelivery::query()
                ->where('id', $id)
                ->where('status', DeliveryStatus::InFlight->value)
                ->update([
                    'status' => DeliveryStatus::Retrying->value,
                    'next_attempt_at' => $now,
                    'outcome_uncertain' => true,
                    'updated_at' => $now,
                ]);

            if ($updated === 1) {
                $resetStuck++;
                $this->dispatchJob($id, $config);
            }
        }

        $lostThreshold = $now->subMinutes(5);
        $lostIds = FormWebhookDelivery::query()
            ->whereIn('status', [DeliveryStatus::Pending->value, DeliveryStatus::Retrying->value])
            ->where(static function (Builder $query) use ($lostThreshold): void {
                $query->where('next_attempt_at', '<=', $lostThreshold)
                    ->orWhere(static function (Builder $inner) use ($lostThreshold): void {
                        $inner->whereNull('next_attempt_at')
                            ->where('created_at', '<=', $lostThreshold);
                    });
            })
            ->orderBy('id')
            ->limit(self::BATCH_SIZE)
            ->pluck('id');

        foreach ($lostIds as $id) {
            if (! is_string($id) || $id === '') {
                continue;
            }

            $this->dispatchJob($id, $config);
            $redispatched++;
        }

        $this->info("Cleared {$clearedSecrets} secret(s), reset {$resetStuck} stuck in-flight delivery(ies), re-dispatched {$redispatched} lost delivery(ies).");

        return self::SUCCESS;
    }

    private function dispatchJob(string $deliveryId, ConfigRepository $config): void
    {
        $job = new DeliverDestinationJob($deliveryId);

        $connection = $config->get('form-builder.integrations.queue.connection');
        if (is_string($connection) && trim($connection) !== '') {
            $job->onConnection(trim($connection));
        }

        $queue = $config->get('form-builder.integrations.queue.name', 'form-destinations');
        if (is_string($queue) && trim($queue) !== '') {
            $job->onQueue(trim($queue));
        }

        dispatch($job);
    }
}
