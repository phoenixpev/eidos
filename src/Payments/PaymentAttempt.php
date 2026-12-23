<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

use Eidos\Forms\Enums\PaymentStatus;

final readonly class PaymentAttempt
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $id,
        public string $formKey,
        public string $fieldPath,
        public string $gateway,
        public ?string $gatewayIntentId,
        public PaymentStatus $status,
        public int $amount,
        public string $currency,
        public string $contextHash,
        public int|string|null $tenantId = null,
        public ?string $draftId = null,
        public array $metadata = [],
    ) {}
}
