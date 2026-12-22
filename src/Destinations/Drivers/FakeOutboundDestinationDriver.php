<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

use Eidos\Forms\Contracts\OutboundDestinationContract;
use Eidos\Forms\Destinations\DeliveryContext;
use Eidos\Forms\Destinations\DeliveryResult;
use Eidos\Forms\Destinations\DeliverySnapshot;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\EndpointConfig;
use Eidos\Forms\Destinations\IdempotencyStrategy;

final class FakeOutboundDestinationDriver implements OutboundDestinationContract
{
    /** @var list<array{endpoint_key: string, driver: string, event: string, payload: array<string, mixed>, excluded_fields: list<string>, delivery_id: string}> */
    private array $recorded = [];

    private ?DeliveryResult $nextResult = null;

    public function driver(): string
    {
        return 'fake';
    }

    public function validateConfig(EndpointConfig $config): void
    {
        // Fake accepts any config for testing.
    }

    public function buildSnapshot(DestinationPayloadSnapshot $payload, EndpointConfig $config): DeliverySnapshot
    {
        $deliveryId = $payload->deliveryId ?? '';
        $envelope = $payload->toWebhookEnvelope($deliveryId, []);

        $this->recorded[] = [
            'endpoint_key' => $config->key,
            'driver' => $config->driver,
            'event' => $payload->event->value,
            'payload' => $envelope,
            'excluded_fields' => $payload->excludedFields,
            'delivery_id' => $deliveryId,
        ];

        return new DeliverySnapshot(
            method: 'POST',
            target: 'https://fake.test/'.$config->key,
            body: json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            headers: ['Content-Type' => 'application/json'],
            files: $payload->files,
        );
    }

    public function attempt(DeliveryContext $context): DeliveryResult
    {
        if ($this->nextResult !== null) {
            $result = $this->nextResult;
            $this->nextResult = null;

            return $result;
        }

        return DeliveryResult::success(200, 1, 'fake_'.$context->delivery->id);
    }

    public function idempotency(): IdempotencyStrategy
    {
        return IdempotencyStrategy::Header;
    }

    public function respondWith(DeliveryResult $result): self
    {
        $this->nextResult = $result;

        return $this;
    }

    /**
     * @return list<array{endpoint_key: string, driver: string, event: string, payload: array<string, mixed>, excluded_fields: list<string>, delivery_id: string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    /**
     * @return list<array{endpoint_key: string, driver: string, event: string, payload: array<string, mixed>, excluded_fields: list<string>, delivery_id: string}>
     */
    public function recordedFor(string $endpointKey): array
    {
        return array_values(array_filter(
            $this->recorded,
            static fn (array $entry): bool => $entry['endpoint_key'] === $endpointKey,
        ));
    }

    public function hasDispatched(string $endpointKey, ?callable $callback = null): bool
    {
        $entries = $this->recordedFor($endpointKey);
        if ($entries === []) {
            return false;
        }

        if ($callback === null) {
            return true;
        }

        foreach ($entries as $entry) {
            if ($callback($entry['payload'], $entry) === true) {
                return true;
            }
        }

        return false;
    }

    public function hasExcluded(string $endpointKey, string $fieldPath): bool
    {
        foreach ($this->recordedFor($endpointKey) as $entry) {
            if (in_array($fieldPath, $entry['excluded_fields'], true)) {
                return true;
            }
        }

        return false;
    }

    public function clear(): void
    {
        $this->recorded = [];
    }
}
