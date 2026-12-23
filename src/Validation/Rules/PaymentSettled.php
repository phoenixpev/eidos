<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation\Rules;

use Closure;
use Eidos\Forms\Enums\PaymentStatus;
use Eidos\Forms\Fields\PaymentField;
use Eidos\Forms\Payments\AmountCalculator;
use Eidos\Forms\Payments\FakePaymentGateway;
use Eidos\Forms\Payments\Models\FormPayment;
use Eidos\Forms\Payments\PaymentContext;
use Eidos\Forms\Payments\PaymentManager;
use Eidos\Forms\Payments\PaymentService;
use Eidos\Forms\Payments\StripeGateway;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Server-authoritative payment verification rule enforcing binding,
 * metadata, livemode, accepted status, single-use, and row-locked mismatch handling.
 */
final class PaymentSettled implements ValidationRule
{
    public ?FormPayment $verifiedPayment = null;

    /**
     * @param  array<string, mixed>  $validatedData
     */
    public function __construct(
        private readonly PaymentField $field,
        private readonly string $formKey = '',
        private readonly string $fieldPath = '',
        private readonly ?string $contextIdempotencyKey = null,
        private readonly int|string|null $tenantId = null,
        private readonly ?string $ownedDraftId = null,
        private readonly array $validatedData = [],
        private readonly int $engineVersion = 1,
        private readonly ?PaymentContext $paymentContext = null,
        private readonly ?PaymentManager $payments = null,
        private readonly ?PaymentService $paymentService = null,
        private readonly AmountCalculator $calculator = new AmountCalculator,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $this->verifiedPayment = null;

        $effectiveFieldPath = $this->fieldPath !== '' ? $this->fieldPath : $attribute;
        $ctx = $this->paymentContext ?? new PaymentContext(
            formKey: $this->formKey,
            fieldPath: $effectiveFieldPath,
            tenantId: $this->tenantId,
            draftId: $this->ownedDraftId,
        );

        try {
            $currency = $this->field->resolveCurrency($this->validatedData);
            $expected = $this->calculator->compute(
                validatedData: $this->validatedData,
                currency: $currency,
                formula: $this->field->getAmountFormula(),
                amountUsing: $this->field->getAmountCallback(),
                context: $ctx,
                engineVersion: $this->engineVersion,
            );
        } catch (InvalidArgumentException) {
            $fail($this->message('form-builder::validation.payment.amount_invalid', 'The payment amount could not be calculated.'));

            return;
        }

        if (! is_array($value)) {
            if (! $expected['required']) {
                return;
            }
            $fail($this->message('form-builder::validation.payment.required', 'Complete your payment before submitting.'));

            return;
        }

        if (($value['status'] ?? null) === 'not_required') {
            if ($expected['required']) {
                $fail($this->message('form-builder::validation.payment.required', 'Complete your payment before submitting.'));
            }

            return;
        }

        $paymentId = $value['paymentId'] ?? null;
        $intentId = $value['intentId'] ?? null;

        if (! is_string($paymentId) || ! Str::isUlid($paymentId) || ! is_string($intentId) || trim($intentId) === '') {
            $fail($this->message('form-builder::validation.payment.required', 'Complete your payment before submitting.'));

            return;
        }

        $normalizedTenant = TenantContext::normalize($this->tenantId);
        $expectedContextHash = $this->contextIdempotencyKey !== null && $this->contextIdempotencyKey !== ''
            ? PaymentService::contextHash($this->contextIdempotencyKey, $effectiveFieldPath)
            : null;

        /** @var FormPayment|null $payment */
        $payment = FormPayment::query()
            ->forTenant($normalizedTenant)
            ->whereKey($paymentId)
            ->where('form_key', $this->formKey)
            ->where('field_path', $effectiveFieldPath)
            ->first();

        if ($payment === null) {
            $fail($this->message('form-builder::validation.payment.invalid', 'The payment reference is invalid.'));

            return;
        }

        $contextMatches = $expectedContextHash !== null && hash_equals($payment->context_hash, $expectedContextHash);
        $draftMatches = $this->ownedDraftId !== null
            && $this->ownedDraftId !== ''
            && $payment->draft_id !== null
            && hash_equals($payment->draft_id, $this->ownedDraftId);

        if (! $contextMatches && ! $draftMatches) {
            $fail($this->message('form-builder::validation.payment.invalid', 'The payment reference is invalid.'));

            return;
        }

        if ($payment->consumed_at !== null) {
            $fail($this->message('form-builder::validation.payment.already_used', 'This payment has already been used.'));

            return;
        }

        if ($payment->gateway_intent_id === null || ! hash_equals($payment->gateway_intent_id, $intentId)) {
            $fail($this->message('form-builder::validation.payment.invalid', 'The payment reference is invalid.'));

            return;
        }

        $manager = $this->resolvePaymentManager();
        $gateway = $manager->driver($payment->gateway);

        try {
            $intent = $gateway->retrieveIntent($payment->gateway_intent_id);
        } catch (Throwable) {
            $fail($this->message('form-builder::validation.payment.not_completed', 'Your payment could not be verified.'));

            return;
        }

        if (! hash_equals($payment->gateway_intent_id, $intent->id)) {
            $fail($this->message('form-builder::validation.payment.invalid', 'The payment reference is invalid.'));

            return;
        }

        $metaPaymentId = isset($intent->metadata['fb_payment_id']) && is_string($intent->metadata['fb_payment_id'])
            ? $intent->metadata['fb_payment_id']
            : null;
        $metaFormKey = isset($intent->metadata['fb_form_key']) && is_string($intent->metadata['fb_form_key'])
            ? $intent->metadata['fb_form_key']
            : null;
        $metaTenantId = isset($intent->metadata['fb_tenant_id']) && is_string($intent->metadata['fb_tenant_id'])
            ? $intent->metadata['fb_tenant_id']
            : '';

        if ($metaPaymentId !== $payment->id || $metaFormKey !== $this->formKey) {
            $fail($this->message('form-builder::validation.payment.invalid', 'The payment reference is invalid.'));

            return;
        }

        $expectedMetaTenant = $normalizedTenant ?? '';
        if ($metaTenantId !== $expectedMetaTenant) {
            $fail($this->message('form-builder::validation.payment.invalid', 'The payment reference is invalid.'));

            return;
        }

        $gatewayLiveMode = null;
        if ($gateway instanceof StripeGateway || $gateway instanceof FakePaymentGateway) {
            $gatewayLiveMode = $gateway->isLiveMode();
        }
        if ($intent->livemode !== $payment->livemode || ($gatewayLiveMode !== null && $intent->livemode !== $gatewayLiveMode)) {
            $fail($this->message('form-builder::validation.payment.invalid', 'The payment mode does not match.'));

            return;
        }

        $acceptedStatuses = $this->field->getAcceptedStatuses();
        if (! in_array($intent->status, $acceptedStatuses, true)) {
            $fallback = $intent->status === PaymentStatus::RequiresPaymentMethod->value
                ? 'Your payment was not completed. Try again or use a different payment method.'
                : 'Your payment has not been completed yet.';
            $fail($this->message('form-builder::validation.payment.not_completed', $fallback));

            return;
        }

        if ($intent->amount !== $expected['amount'] || strtolower($intent->currency) !== strtolower($expected['currency'])) {
            $service = $this->resolvePaymentService($manager);
            $service->handleAmountMismatch(
                payment: $payment,
                intent: $intent,
                expectedAmount: $expected['amount'],
                expectedCurrency: $expected['currency'],
                policy: $this->field->getAmountMismatchPolicy(),
                gateway: $gateway,
            );
            $fail($this->message('form-builder::validation.payment.amount_mismatch', 'The order total changed after payment.'));

            return;
        }

        $resolvedStatus = PaymentStatus::tryFrom($intent->status);
        if ($resolvedStatus !== null && $payment->status->canTransitionTo($resolvedStatus)) {
            $payment->status = $resolvedStatus;
            $payment->save();
        }

        $this->verifiedPayment = $payment;
    }

    private function resolvePaymentManager(): PaymentManager
    {
        if ($this->payments !== null) {
            return $this->payments;
        }

        return IlluminateContainer::getInstance()->make(PaymentManager::class);
    }

    private function resolvePaymentService(PaymentManager $manager): PaymentService
    {
        if ($this->paymentService !== null) {
            return $this->paymentService;
        }

        $container = IlluminateContainer::getInstance();
        if ($container->bound(PaymentService::class)) {
            return $container->make(PaymentService::class);
        }

        return new PaymentService($manager, $this->calculator);
    }

    /**
     * @param  array<string, int|float|string>  $replace
     */
    private function message(string $key, string $fallback, array $replace = []): string
    {
        try {
            if (function_exists('trans')) {
                $translated = trans($key, $replace);
                if (is_string($translated) && $translated !== '' && $translated !== $key) {
                    return $translated;
                }
            }
        } catch (Throwable) {
            // Fall back cleanly outside Laravel translator context.
        }

        $message = $fallback;
        foreach ($replace as $name => $val) {
            $message = str_replace(':'.$name, (string) $val, $message);
        }

        return $message;
    }
}
