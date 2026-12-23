<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Destinations\AttemptOutcome;
use Eidos\Forms\Destinations\DeliveryResult;
use Eidos\Forms\Destinations\DeliveryStatus;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Events\DestinationDeliveryFailed;
use Eidos\Forms\Jobs\DeliverDestinationJob;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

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
        $failedStuck = 0;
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
        $storeBodyRaw = $config->get('form-builder.integrations.log.store_request_body', true);
        $storeBody = is_bool($storeBodyRaw) ? $storeBodyRaw : true;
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

            $failAttributes = [
                'status' => DeliveryStatus::Failed->value,
                'next_attempt_at' => null,
                'completed_at' => $now,
                'last_error_code' => 'stuck_in_flight_exhausted',
                'last_error_message' => 'Delivery remained in_flight past stale threshold with max attempts reached.',
                'outcome_uncertain' => true,
                'updated_at' => $now,
            ];
            if (! $storeBody) {
                $failAttributes['request_body'] = null;
            }

            $failed = FormWebhookDelivery::query()
                ->where('id', $id)
                ->where('status', DeliveryStatus::InFlight->value)
                ->whereColumn('attempt_count', '>=', 'max_attempts')
                ->update($failAttributes);

            if ($failed === 1) {
                $failedStuck++;
                /** @var FormWebhookDelivery|null $failedDelivery */
                $failedDelivery = FormWebhookDelivery::query()->find($id);
                if ($failedDelivery !== null) {
                    Event::dispatch(new DestinationDeliveryFailed(
                        $failedDelivery,
                        new DeliveryResult(
                            outcome: AttemptOutcome::Unknown,
                            errorCode: 'stuck_in_flight_exhausted',
                            errorMessage: 'Delivery remained in_flight past stale threshold with max attempts reached.',
                            outcomeUncertain: true,
                        ),
                    ));
                }

                continue;
            }

            $updated = FormWebhookDelivery::query()
                ->where('id', $id)
                ->where('status', DeliveryStatus::InFlight->value)
                ->whereColumn('attempt_count', '<', 'max_attempts')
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

            // Atomically lease the row forward before re-dispatching so concurrent sweeps do not storm or starve #201+.
            $advanced = FormWebhookDelivery::query()
                ->where('id', $id)
                ->whereIn('status', [DeliveryStatus::Pending->value, DeliveryStatus::Retrying->value])
                ->where(static function (Builder $query) use ($lostThreshold): void {
                    $query->where('next_attempt_at', '<=', $lostThreshold)
                        ->orWhere(static function (Builder $inner) use ($lostThreshold): void {
                            $inner->whereNull('next_attempt_at')
                                ->where('created_at', '<=', $lostThreshold);
                        });
                })
                ->update([
                    'next_attempt_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($advanced === 1) {
                $this->dispatchJob($id, $config);
                $redispatched++;
            }
        }

        if ($resetStuck > 0 || $failedStuck > 0 || $redispatched > 0) {
            Log::warning('Destination sweeper recovered deliveries.', [
                'cleared_secrets' => $clearedSecrets,
                'reset_stuck' => $resetStuck,
                'failed_stuck' => $failedStuck,
                'redispatched' => $redispatched,
            ]);
        }

        $this->info("Cleared {$clearedSecrets} secret(s), reset {$resetStuck} stuck in-flight delivery(ies), failed {$failedStuck} exhausted stuck delivery(ies), re-dispatched {$redispatched} lost delivery(ies).");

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
