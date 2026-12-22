<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

final class OutgoingDelivery
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers,
        public string $body,
        public readonly string $deliveryId,
        public readonly string $endpointKey,
        public readonly string $driver,
        public readonly DestinationEvent $event,
    ) {}

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function withBody(string $body): self
    {
        $this->body = $body;

        return $this;
    }
}
