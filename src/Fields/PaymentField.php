<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\ProvidesLintChecks;
use Eidos\Forms\Enums\AmountMismatch;
use Eidos\Forms\Enums\PaymentStatus;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Payments\CurrencyExponent;
use Eidos\Forms\Payments\IntentRequest;
use Eidos\Forms\Payments\PaymentContext;
use Eidos\Forms\Payments\PaymentManager;
use Eidos\Forms\Support\AnswerPiper;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Support\Facades\URL;
use stdClass;

class PaymentField extends AbstractField implements ProvidesLintChecks
{
    protected ?string $gateway = null;

    protected ?string $currency = null;

    protected ?string $currencyFrom = null;

    protected ?string $amountFormula = null;

    /** @var (Closure(array<string, mixed>, PaymentContext): int)|null */
    protected ?Closure $amountCallback = null;

    /** @var list<string> */
    protected array $amountDependsOn = [];

    protected ?string $descriptionTemplate = null;

    protected ?string $receiptEmailFrom = null;

    /** @var (Closure(PaymentContext): ?string)|null */
    protected ?Closure $customerCallback = null;

    protected bool $captureLater = false;

    protected bool $allowProcessing = false;

    protected bool $allowRedirectMethods = false;

    protected AmountMismatch $onAmountMismatch = AmountMismatch::Reject;

    /** @var (Closure(array<string, mixed>, PaymentContext): array<string, mixed>)|null */
    protected ?Closure $intentParamsCallback = null;

    protected bool $lockAmountInputsAfterPayment = true;

    public function __construct(string $name)
    {
        parent::__construct($name);
        $this->pii(PiiCategory::Financial);
    }

    public function getComponent(): string
    {
        return 'payment';
    }

    public function gateway(string $gateway): static
    {
        $this->gateway = trim($gateway);

        return $this;
    }

    public function resolveGateway(): string
    {
        if ($this->gateway !== null && $this->gateway !== '') {
            return $this->gateway;
        }

        try {
            if (function_exists('config')) {
                $default = config('form-builder.payments.default', 'stripe');
                if (is_string($default) && trim($default) !== '') {
                    return trim($default);
                }
            }
        } catch (\Throwable) {
            // Fall back outside Laravel container.
        }

        return 'stripe';
    }

    public function currency(string $currency): static
    {
        $this->currency = strtolower(trim($currency));

        return $this;
    }

    public function currencyFrom(string $fieldPath): static
    {
        $this->currencyFrom = $this->validateSafeFieldPath($fieldPath, 'currencyFrom');

        return $this;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function resolveCurrency(array $state = []): string
    {
        if ($this->currencyFrom !== null) {
            $raw = PathResolver::get($state, $this->currencyFrom);
            if (is_string($raw) && preg_match('/\A[A-Za-z]{3}\z/', trim($raw)) === 1) {
                $candidate = strtolower(trim($raw));
                $allowed = $this->allowedCurrencies();
                if ($allowed === [] || in_array($candidate, $allowed, true)) {
                    return $candidate;
                }
            }
        }

        if ($this->currency !== null && $this->currency !== '') {
            return $this->currency;
        }

        try {
            if (function_exists('config')) {
                $default = config('form-builder.payments.currency', 'gbp');
                if (is_string($default) && trim($default) !== '') {
                    return strtolower(trim($default));
                }
            }
        } catch (\Throwable) {
            // Fall back outside Laravel container.
        }

        return 'gbp';
    }

    public function amount(string $formula): static
    {
        $this->amountFormula = $formula;

        return $this;
    }

    public function getAmountFormula(): ?string
    {
        return $this->amountFormula;
    }

    /**
     * @param  Closure(array<string, mixed>, PaymentContext): int  $callback
     */
    public function amountUsing(Closure $callback): static
    {
        $this->amountCallback = $callback;

        return $this;
    }

    /**
     * @return (Closure(array<string, mixed>, PaymentContext): int)|null
     */
    public function getAmountCallback(): ?Closure
    {
        return $this->amountCallback;
    }

    /**
     * @param  list<string>  $fields
     */
    public function amountDependsOn(array $fields): static
    {
        $validated = [];
        foreach ($fields as $fieldPath) {
            $validated[] = $this->validateSafeFieldPath($fieldPath, 'amountDependsOn');
        }
        $this->amountDependsOn = array_values(array_unique($validated));

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAmountDependencies(): array
    {
        if ($this->amountDependsOn !== []) {
            return $this->amountDependsOn;
        }

        if ($this->amountFormula === null || trim($this->amountFormula) === '') {
            return [];
        }

        try {
            $ast = (new FormulaParser)->parse($this->amountFormula);

            return $ast->getDependencies()['fields'];
        } catch (\Throwable) {
            return [];
        }
    }

    public function description(string $template): static
    {
        $this->descriptionTemplate = $template;

        return $this;
    }

    public function receiptEmailFrom(string $fieldPath): static
    {
        $this->receiptEmailFrom = $this->validateSafeFieldPath($fieldPath, 'receiptEmailFrom');

        return $this;
    }

    /**
     * @param  Closure(PaymentContext): ?string  $callback
     */
    public function customerUsing(Closure $callback): static
    {
        $this->customerCallback = $callback;

        return $this;
    }

    public function captureLater(bool $captureLater = true): static
    {
        $this->captureLater = $captureLater;

        return $this;
    }

    public function shouldCaptureLater(): bool
    {
        return $this->captureLater;
    }

    public function allowProcessing(bool $allow = true): static
    {
        $this->allowProcessing = $allow;

        return $this;
    }

    public function allowsProcessing(): bool
    {
        return $this->allowProcessing;
    }

    public function allowRedirectMethods(bool $allow = true): static
    {
        $this->allowRedirectMethods = $allow;

        return $this;
    }

    public function allowsRedirectMethods(): bool
    {
        if ($this->allowRedirectMethods) {
            return true;
        }

        try {
            if (function_exists('config')) {
                return config('form-builder.payments.allow_redirect_methods', false) === true;
            }
        } catch (\Throwable) {
            // Ignore outside Laravel container.
        }

        return false;
    }

    public function onAmountMismatch(AmountMismatch|string $policy): static
    {
        $this->onAmountMismatch = is_string($policy)
            ? AmountMismatch::from($policy)
            : $policy;

        return $this;
    }

    public function getAmountMismatchPolicy(): AmountMismatch
    {
        return $this->onAmountMismatch;
    }

    /**
     * @param  Closure(array<string, mixed>, PaymentContext): array<string, mixed>  $callback
     */
    public function intentParamsUsing(Closure $callback): static
    {
        $this->intentParamsCallback = $callback;

        return $this;
    }

    public function lockAmountInputsAfterPayment(bool $lock = true): static
    {
        $this->lockAmountInputsAfterPayment = $lock;

        return $this;
    }

    public function locksAmountInputsAfterPayment(): bool
    {
        return $this->lockAmountInputsAfterPayment;
    }

    /**
     * @return list<string>
     */
    public function getAcceptedStatuses(): array
    {
        $statuses = [PaymentStatus::Succeeded->value];
        if ($this->allowProcessing) {
            $statuses[] = PaymentStatus::Processing->value;
        }
        if ($this->captureLater) {
            $statuses[] = PaymentStatus::RequiresCapture->value;
        }

        return $statuses;
    }

    public function assertValidConfiguration(): void
    {
        $hasFormula = $this->amountFormula !== null && trim($this->amountFormula) !== '';
        $hasCallback = $this->amountCallback !== null;

        if ($hasFormula === $hasCallback) {
            throw new InvalidFieldConfigurationException(
                "PaymentField [{$this->name}] requires exactly one of amount() or amountUsing()."
            );
        }
    }

    /**
     * @param  array<string, mixed>  $validatedData
     */
    public function buildIntentRequest(
        int $amount,
        string $currency,
        array $validatedData,
        PaymentContext $context,
    ): IntentRequest {
        $description = '';
        if ($this->descriptionTemplate !== null && $this->descriptionTemplate !== '') {
            $description = AnswerPiper::interpolate($this->descriptionTemplate, $validatedData);
        }

        $receiptEmail = null;
        if ($this->receiptEmailFrom !== null) {
            $rawEmail = PathResolver::get($validatedData, $this->receiptEmailFrom);
            if (is_string($rawEmail) && trim($rawEmail) !== '') {
                $receiptEmail = trim($rawEmail);
            }
        }

        $customerId = null;
        if ($this->customerCallback !== null) {
            $resolvedCustomer = ($this->customerCallback)($context);
            if (is_string($resolvedCustomer) && trim($resolvedCustomer) !== '') {
                $customerId = trim($resolvedCustomer);
            }
        }

        $extraParams = [];
        if ($this->intentParamsCallback !== null) {
            $result = ($this->intentParamsCallback)($validatedData, $context);
            $extraParams = $result;
        }

        return new IntentRequest(
            amount: $amount,
            currency: strtolower($currency),
            description: $description,
            captureLater: $this->captureLater,
            allowRedirects: $this->allowsRedirectMethods(),
            receiptEmail: $receiptEmail,
            customerId: $customerId,
            extraParams: $extraParams,
        );
    }

    public function signedReturnUrl(string $formKey, string $paymentId, int $ttlMinutes = 60): ?string
    {
        if (! $this->allowsRedirectMethods() || $formKey === '' || $paymentId === '') {
            return null;
        }

        try {
            if (class_exists(URL::class)) {
                return URL::temporarySignedRoute(
                    'form-builder.payments.return',
                    now()->addMinutes(max(1, $ttlMinutes)),
                    [
                        'formKey' => $formKey,
                        'payment' => $paymentId,
                    ],
                );
            }
        } catch (\Throwable) {
            // Return null if route or URL facade is unavailable.
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>
     */
    public function lintIssues(string $path, array $context = []): array
    {
        $issues = [];
        $hasFormula = $this->amountFormula !== null && trim($this->amountFormula) !== '';
        $hasCallback = $this->amountCallback !== null;

        if ($hasFormula === $hasCallback) {
            $issues[] = [
                'rule' => 'payment_amount_configuration',
                'severity' => 'error',
                'path' => $path,
                'message' => "PaymentField [{$path}] must define exactly one of amount() or amountUsing().",
                'meta' => new stdClass,
            ];
        }

        $form = $context['form'] ?? null;
        if ($form instanceof AbstractForm) {
            $config = $form->getConfig();
            if ($this->allowsRedirectMethods() && ! $config->draftsEnabled() && ! $config->autosaveEnabled()) {
                $issues[] = [
                    'rule' => 'payment_redirects_require_drafts',
                    'severity' => 'error',
                    'path' => $path,
                    'message' => "PaymentField [{$path}] enables redirect payment methods without drafts or autosave.",
                    'meta' => new stdClass,
                ];
            }

            if ($config->getBotDetectionStack() === null) {
                $issues[] = [
                    'rule' => 'payment_bot_detection_recommended',
                    'severity' => 'warning',
                    'path' => $path,
                    'message' => "PaymentField [{$path}] should enable bot detection for guest card-testing protection.",
                    'meta' => new stdClass,
                ];
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $currency = $this->resolveCurrency();
        $formKey = isset($context['formId']) && is_string($context['formId']) ? $context['formId'] : '';
        $fieldPath = isset($context['path']) && is_string($context['path']) ? $context['path'] : $this->getPath();
        $prefix = '_form-builder';
        if (isset($context['routePrefix']) && is_string($context['routePrefix']) && trim($context['routePrefix'], '/') !== '') {
            $prefix = trim($context['routePrefix'], '/');
        } else {
            try {
                if (function_exists('config')) {
                    $configuredPrefix = config('form-builder.route_prefix', '_form-builder');
                    if (is_string($configuredPrefix) && trim($configuredPrefix, '/') !== '') {
                        $prefix = trim($configuredPrefix, '/');
                    }
                }
            } catch (\Throwable) {
                // Fall back outside Laravel container.
            }
        }

        $clientConfig = [];
        try {
            $container = IlluminateContainer::getInstance();
            if ($container->bound(PaymentManager::class)) {
                $paymentCtx = new PaymentContext(
                    formKey: $formKey,
                    fieldPath: $fieldPath,
                    locale: isset($context['locale']) && is_string($context['locale']) ? $context['locale'] : null,
                );
                $clientConfig = $container->make(PaymentManager::class)->driver($this->resolveGateway())->clientConfig($paymentCtx);
            }
        } catch (\Throwable) {
            $clientConfig = [];
        }

        $baseUrl = $formKey !== '' && $fieldPath !== ''
            ? "/{$prefix}/".rawurlencode($formKey).'/payments/'.rawurlencode($fieldPath)
            : '';

        return [
            'payment' => [
                'gateway' => $this->resolveGateway(),
                'client' => $clientConfig,
                'currency' => $currency,
                'amount' => [
                    'formula' => $this->amountFormula,
                    'dependencies' => $this->getAmountDependencies(),
                    'quoted' => $this->amountCallback !== null,
                    'exponent' => CurrencyExponent::for($currency),
                ],
                'quoteEndpoint' => $baseUrl !== '' ? "{$baseUrl}/quote" : '',
                'intentEndpoint' => $baseUrl !== '' ? "{$baseUrl}/intent" : '',
                'returnUrl' => null,
                'allowRedirects' => $this->allowsRedirectMethods(),
                'captureLater' => $this->captureLater,
                'lockAmountInputs' => $this->lockAmountInputsAfterPayment,
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function allowedCurrencies(): array
    {
        try {
            if (function_exists('config')) {
                $raw = config('form-builder.payments.allowed_currencies', []);
                if (is_array($raw)) {
                    return array_values(array_map(
                        static fn (mixed $c): string => is_string($c) ? strtolower(trim($c)) : '',
                        $raw,
                    ));
                }
            }
        } catch (\Throwable) {
            // Fall back outside Laravel container.
        }

        return [];
    }
}
