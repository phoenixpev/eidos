<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

final class GatewayIntent
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $id,
        public string $status,
        public int $amount,
        public string $currency,
        public array $metadata = [],
        public ?string $clientSecret = null,
        public ?string $lastErrorCode = null,
        public bool $livemode = false,
    ) {}
}
