<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Drivers\Destination\DestinationPayload;
use Eidos\Forms\Drivers\Destination\DestinationResult;
use Eidos\Forms\Forms\AbstractForm;

interface DestinationDriverContract
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function deliver(
        AbstractForm $form,
        DestinationPayload $payload,
        array $config = [],
    ): DestinationResult;

    public function isTransactional(): bool;
}
