<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class PaymentAmountMismatched implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $paymentId,
        public string $formKey,
        public int|string|null $tenantId,
        public int $expectedAmount,
        public string $expectedCurrency,
        public int $paidAmount,
        public string $paidCurrency,
        public string $policy,
        public string $status,
    ) {}

    /**
     * @return array{
     *     payment_id: string,
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     expected_amount: int,
     *     expected_currency: string,
     *     paid_amount: int,
     *     paid_currency: string,
     *     policy: string,
     *     status: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'payment_id' => $this->paymentId,
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'expected_amount' => $this->expectedAmount,
            'expected_currency' => $this->expectedCurrency,
            'paid_amount' => $this->paidAmount,
            'paid_currency' => $this->paidCurrency,
            'policy' => $this->policy,
            'status' => $this->status,
        ];
    }
}
