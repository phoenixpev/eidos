<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Destinations\DeliveryResult;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DestinationDeliveryFailed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormWebhookDelivery $delivery,
        public DeliveryResult $result,
    ) {}

    /**
     * @return array<string, int|string|bool|null>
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
            'outcome' => $this->result->outcome->value,
            'http_status' => $this->result->httpStatus,
            'error_code' => $this->result->errorCode,
            'outcome_uncertain' => $this->result->outcomeUncertain,
            'completed_at' => $this->delivery->completed_at?->toIso8601String(),
        ];
    }
}
