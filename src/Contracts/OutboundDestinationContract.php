<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Destinations\DeliveryContext;
use Eidos\Forms\Destinations\DeliveryResult;
use Eidos\Forms\Destinations\DeliverySnapshot;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\EndpointConfig;
use Eidos\Forms\Destinations\IdempotencyStrategy;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;

interface OutboundDestinationContract
{
    /**
     * Unique driver identifier, e.g. 'webhook', 'slack', 'teams', 'google_sheets'.
     */
    public function driver(): string;

    /**
     * Validate static endpoint configuration.
     *
     * @throws InvalidDestinationConfigException
     */
    public function validateConfig(EndpointConfig $config): void;

    /**
     * Build the request snapshot persisted (encrypted) on the delivery row.
     */
    public function buildSnapshot(DestinationPayloadSnapshot $payload, EndpointConfig $config): DeliverySnapshot;

    /**
     * Perform exactly one delivery attempt. Must not throw for HTTP/network failures.
     */
    public function attempt(DeliveryContext $context): DeliveryResult;

    public function idempotency(): IdempotencyStrategy;
}
