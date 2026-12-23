<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DestinationDeliveryQueued implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormWebhookDelivery $delivery,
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
            'form_version' => $this->delivery->form_version,
            'submission_id' => $this->delivery->submission_id,
            'submission_reference' => $this->delivery->submission_reference,
            'event' => $this->delivery->event,
            'status' => $this->delivery->status->value,
            'tenant_id' => $this->delivery->tenant_id,
            'replay_of_id' => $this->delivery->replay_of_id,
            'replay_seq' => $this->delivery->replay_seq,
            'triggered_by' => $this->delivery->triggered_by,
        ];
    }
}
