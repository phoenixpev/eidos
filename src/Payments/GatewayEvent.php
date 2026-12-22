<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

use Carbon\CarbonImmutable;

final readonly class GatewayEvent
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $gateway,
        public string $eventId,
        public string $type,
        public ?string $intentId,
        public ?int $amountRefunded,
        public ?string $errorCode,
        public CarbonImmutable $createdAt,
        public array $payload = [],
        public array $metadata = [],
    ) {}
}
