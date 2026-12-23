<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

use Closure;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Formulas\FormulaEvaluator;
use InvalidArgumentException;

final class AmountCalculator
{
    public function __construct(
        private readonly FormulaEvaluator $evaluator = new FormulaEvaluator,
    ) {}

    /**
     * Compute the authoritative payment amount in minor units.
     *
     * @param  array<string, mixed>  $validatedData
     * @param  (Closure(array<string, mixed>, PaymentContext): mixed)|null  $amountUsing
     * @return array{amount: int, currency: string, formatted: string, required: bool}
     *
     * @throws InvalidArgumentException
     */
    public function compute(
        array $validatedData,
        string $currency,
        ?string $formula = null,
        ?Closure $amountUsing = null,
        ?PaymentContext $context = null,
        int $engineVersion = 1,
    ): array {
        $normalizedCurrency = strtolower(trim($currency));
        if (preg_match('/\A[a-z]{3}\z/', $normalizedCurrency) !== 1) {
            throw new InvalidArgumentException('Invalid ISO 4217 currency code.');
        }

        if ($amountUsing !== null) {
            $ctx = $context ?? new PaymentContext(formKey: '', fieldPath: '');
            $raw = $amountUsing($validatedData, $ctx);
            if (! is_int($raw)) {
                throw new InvalidArgumentException('payment.amount_invalid');
            }
            if ($raw < 0) {
                throw new InvalidArgumentException('payment.amount_invalid');
            }

            return [
                'amount' => $raw,
                'currency' => $normalizedCurrency,
                'formatted' => CurrencyExponent::formatMinor($raw, $normalizedCurrency),
                'required' => $raw > 0,
            ];
        }

        if ($formula === null || trim($formula) === '') {
            throw new InvalidArgumentException('payment.amount_invalid');
        }

        $result = $engineVersion >= 2
            ? $this->evaluator->evaluateV2($formula, new EvaluationContext(state: $validatedData))
            : $this->evaluator->evaluate($formula, $validatedData);

        if ($result === null) {
            throw new InvalidArgumentException('payment.amount_invalid');
        }

        if (is_string($result) && is_numeric($result)) {
            $result = (float) $result;
        }

        if (! is_int($result) && ! is_float($result)) {
            throw new InvalidArgumentException('payment.amount_invalid');
        }

        $major = (float) $result;
        if (! is_finite($major) || $major < 0.0) {
            throw new InvalidArgumentException('payment.amount_invalid');
        }

        $minor = CurrencyExponent::toMinor($major, $normalizedCurrency);
        if ($minor < 0) {
            throw new InvalidArgumentException('payment.amount_invalid');
        }

        return [
            'amount' => $minor,
            'currency' => $normalizedCurrency,
            'formatted' => CurrencyExponent::formatMinor($minor, $normalizedCurrency),
            'required' => $minor > 0,
        ];
    }
}
