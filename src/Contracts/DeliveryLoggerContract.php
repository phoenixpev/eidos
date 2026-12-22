<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Destinations\AttemptRecord;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;

interface DeliveryLoggerContract
{
    public function recordAttempt(FormWebhookDelivery $delivery, AttemptRecord $attempt): void;
}
