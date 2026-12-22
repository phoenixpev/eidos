<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DestinationDeliverySucceeded implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormWebhookDelivery $delivery,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'delivery_id' => $this->delivery->id,
            'endpoint_id' => $this->delivery->endpoint_id,
            'endpoint_key' => $this->delivery->endpoint_key,
            'driver' => $this->delivery->driver,
            'form_key' => $this->delivery->form_key,
            'submission_id' => $this->delivery->submission_id,
            'submission_reference' => $this->delivery->submission_reference,
            'event' => $this->delivery->event,
            'tenant_id' => $this->delivery->tenant_id,
            'attempt_count' => $this->delivery->attempt_count,
            'http_status' => $this->delivery->last_http_status,
            'latency_ms' => $this->delivery->last_latency_ms,
            'external_id' => $this->delivery->external_id,
            'completed_at' => $this->delivery->completed_at?->toIso8601String(),
        ];
    }
}
