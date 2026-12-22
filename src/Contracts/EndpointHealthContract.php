<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Destinations\Admission;
use Eidos\Forms\Destinations\DeliveryResult;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;

interface EndpointHealthContract
{
    public function onSuccess(FormDestinationEndpoint $endpoint): void;

    public function onFailure(FormDestinationEndpoint $endpoint, DeliveryResult $result): void;

    public function admit(FormDestinationEndpoint $endpoint): Admission;
}
