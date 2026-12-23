<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Destinations\AttemptOutcome;
use Eidos\Forms\Destinations\DeliveryResult;
use Eidos\Forms\Destinations\DeliveryService;
use Eidos\Forms\Destinations\DeliveryStatus;
use Eidos\Forms\Destinations\Middleware\ThrottlesDestination;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Events\DestinationDeliveryFailed;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queued outbound destination delivery job.
 *
 * Intentionally omits `$tries` and uses `retryUntil()` so business retries are governed
 * solely by `max_attempts` and `integrations.retry.max_window_hours`.
 */
final class DeliverDestinationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public readonly CarbonImmutable $enqueuedAt;

    public function __construct(
        public readonly string $deliveryId,
        ?CarbonImmutable $enqueuedAt = null,
    ) {
        $this->enqueuedAt = $enqueuedAt ?? CarbonImmutable::now('UTC');
    }

    public function retryUntil(): DateTimeInterface
    {
        $maxWindowHours = 72;
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.integrations.retry.max_window_hours', 72);
            if (is_numeric($configured) && (int) $configured >= 1) {
                $maxWindowHours = (int) $configured;
            }
        }

        return $this->enqueuedAt->addHours($maxWindowHours);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        $timeoutSeconds = 10;
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.integrations.webhooks.timeout_seconds', 10);
            if (is_numeric($configured) && (int) $configured >= 1) {
                $timeoutSeconds = (int) $configured;
            }
        }

        $middleware = [
            (new WithoutOverlapping("fb-delivery:{$this->deliveryId}"))
                ->releaseAfter(10)
                ->expireAfter(max(180, $timeoutSeconds + 120)),
            new ThrottlesDestination($this->deliveryId),
        ];

        // Select lightweight metadata first so non-Sheets deliveries never load or decrypt request_body.
        /** @var FormWebhookDelivery|null $meta */
        $meta = FormWebhookDelivery::query()
            ->select(['id', 'driver'])
            ->whereKey($this->deliveryId)
            ->first();

        if ($meta !== null && $meta->driver === 'google_sheets') {
            /** @var FormWebhookDelivery|null $delivery */
            $delivery = FormWebhookDelivery::query()
                ->select(['id', 'driver', 'request_body'])
                ->whereKey($this->deliveryId)
                ->first();

            $body = $delivery?->request_body;
            $decoded = is_string($body) && $body !== '' ? json_decode($body, true) : null;
            if (is_array($decoded)) {
                $spreadsheetId = $decoded['spreadsheet_id'] ?? null;
                $sheet = $decoded['sheet'] ?? null;
                if (is_string($spreadsheetId) && $spreadsheetId !== '' && is_string($sheet) && $sheet !== '') {
                    // Serialize Google Sheets writes per tab so concurrent Upsert/LookupBeforeWrite deliveries cannot double-append.
                    $middleware[] = (new WithoutOverlapping("fb-sheets:{$spreadsheetId}:{$sheet}"))
                        ->releaseAfter(5)
                        ->expireAfter(300);
                }
            }
        }

        return $middleware;
    }

    public function handle(DeliveryService $deliveryService): void
    {
        $delaySeconds = $deliveryService->process($this->deliveryId);
        if ($delaySeconds !== null && $delaySeconds > 0) {
            $this->release($delaySeconds);
        }
    }

    public function failed(?Throwable $exception = null): void
    {
        $now = CarbonImmutable::now('UTC');
        $storeBody = true;
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.integrations.log.store_request_body', true);
            $storeBody = is_bool($configured) ? $configured : true;
        }

        $attributes = [
            'status' => DeliveryStatus::Failed->value,
            'last_error_code' => 'retry_window_exhausted',
            'last_error_message' => 'Delivery job retry window expired before completion.',
            'next_attempt_at' => null,
            'completed_at' => $now,
            'updated_at' => $now,
        ];

        if (! $storeBody) {
            $attributes['request_body'] = null;
        }

        $updated = FormWebhookDelivery::query()
            ->where('id', $this->deliveryId)
            ->whereIn('status', [
                DeliveryStatus::Pending->value,
                DeliveryStatus::InFlight->value,
                DeliveryStatus::Retrying->value,
            ])
            ->update($attributes);

        if ($updated !== 1) {
            return;
        }

        Log::warning('Destination delivery job exhausted retry window.', [
            'delivery_id' => $this->deliveryId,
            'exception' => $exception !== null ? $exception::class : null,
        ]);

        /** @var FormWebhookDelivery|null $delivery */
        $delivery = FormWebhookDelivery::query()->find($this->deliveryId);
        if ($delivery === null) {
            return;
        }

        Event::dispatch(new DestinationDeliveryFailed(
            $delivery,
            new DeliveryResult(
                outcome: AttemptOutcome::Unknown,
                errorCode: 'retry_window_exhausted',
                errorMessage: 'Delivery job retry window expired before completion.',
                outcomeUncertain: true,
            ),
        ));
    }
}
