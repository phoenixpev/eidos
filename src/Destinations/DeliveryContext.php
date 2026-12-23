<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Eidos\Forms\Destinations\Connections\ConnectionCredentials;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Illuminate\Http\Client\PendingRequest;

final readonly class DeliveryContext
{
    /**
     * @param  list<string>  $scrubStrings
     */
    public function __construct(
        public FormWebhookDelivery $delivery,
        public EndpointConfig $endpoint,
        public DeliverySnapshot $snapshot,
        public int $attemptNumber,
        public bool $previousOutcomeUncertain,
        public ?PendingRequest $http = null,
        public ?ConnectionCredentials $connection = null,
        public ?DestinationHttpClientFactory $httpFactory = null,
        public array $scrubStrings = [],
    ) {}
}
