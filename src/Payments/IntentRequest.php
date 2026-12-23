<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

final readonly class IntentRequest
{
    /**
     * @param  array<string, string>  $metadata
     * @param  array<string, mixed>  $extraParams
     */
    public function __construct(
        public int $amount,
        public string $currency,
        public string $description = '',
        public bool $captureLater = false,
        public bool $allowRedirects = false,
        public ?string $receiptEmail = null,
        public ?string $customerId = null,
        public array $metadata = [],
        public array $extraParams = [],
    ) {}
}
