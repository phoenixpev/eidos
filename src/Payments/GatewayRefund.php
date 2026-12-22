<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

final readonly class GatewayRefund
{
    public function __construct(
        public string $id,
        public string $intentId,
        public int $amount,
        public string $currency,
        public string $status,
    ) {}
}
