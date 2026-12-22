<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class PaymentConsumed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $paymentId,
        public string $formKey,
        public int|string|null $tenantId,
        public int $amount,
        public string $currency,
        public string $status,
        public ?string $submissionId = null,
    ) {}

    /**
     * @return array{
     *     payment_id: string,
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     amount: int,
     *     currency: string,
     *     status: string,
     *     submission_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'payment_id' => $this->paymentId,
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'submission_id' => $this->submissionId,
        ];
    }
}
