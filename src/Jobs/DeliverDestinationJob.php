<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Destinations\DeliveryService;
use Eidos\Forms\Destinations\Middleware\ThrottlesDestination;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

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
        $middleware = [
            (new WithoutOverlapping("fb-delivery:{$this->deliveryId}"))->releaseAfter(10),
            new ThrottlesDestination($this->deliveryId),
        ];

        $delivery = FormWebhookDelivery::query()->find($this->deliveryId);
        if ($delivery instanceof FormWebhookDelivery && $delivery->driver === 'google_sheets') {
            $body = $delivery->request_body;
            $decoded = is_string($body) && $body !== '' ? json_decode($body, true) : null;
            if (is_array($decoded)) {
                $spreadsheetId = $decoded['spreadsheet_id'] ?? null;
                $sheet = $decoded['sheet'] ?? null;
                if (is_string($spreadsheetId) && $spreadsheetId !== '' && is_string($sheet) && $sheet !== '') {
                    // Serialize Google Sheets writes per tab so concurrent Upsert/LookupBeforeWrite deliveries cannot double-append.
                    $middleware[] = (new WithoutOverlapping("fb-sheets:{$spreadsheetId}:{$sheet}"))->releaseAfter(5);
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
}
