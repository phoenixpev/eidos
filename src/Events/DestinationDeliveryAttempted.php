<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Destinations\AttemptRecord;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DestinationDeliveryAttempted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormWebhookDelivery $delivery,
        public AttemptRecord $attempt,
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
            'tenant_id' => $this->delivery->tenant_id,
            'status' => $this->delivery->status->value,
            'attempt_number' => $this->attempt->attemptNumber,
            'outcome' => $this->attempt->outcome->value,
            'http_status' => $this->attempt->httpStatus,
            'duration_ms' => $this->attempt->durationMs,
            'error_code' => $this->attempt->errorCode,
            'retry_after_seconds' => $this->attempt->retryAfterSeconds,
        ];
    }
}
