<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\BlockContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Fields\PaymentField;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Payments\AmountCalculator;
use Eidos\Forms\Payments\Models\FormPayment;
use Eidos\Forms\Payments\PaymentContext;
use Eidos\Forms\Payments\PaymentService;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Validation\FormValidator;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

final class PaymentController
{
    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly AmountCalculator $calculator,
        private readonly FormValidator $validator,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function quote(Request $request, string $formKey, string $field): JsonResponse
    {
        $this->reflashSession($request);

        $resolved = $this->resolveField($request, $formKey, $field);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $form, $paymentField, $normalizedField] = $resolved;

        $inputValidator = $this->validatorFactory->make($request->all(), [
            'values' => ['required', 'array'],
        ]);
        if ($inputValidator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $inputValidator->errors()->toArray(),
            ], 422);
        }

        /** @var array<string, mixed> $values */
        $values = $inputValidator->validated()['values'];
        $user = $request->user();
        $paymentCtx = new PaymentContext(
            formKey: $context->formId,
            fieldPath: $normalizedField,
            tenantId: $context->tenantId,
            user: $user instanceof Authenticatable ? $user : null,
            ownerKey: $context->ownerKey,
            contextHash: PaymentService::contextHash($context->idempotencyKey, $normalizedField),
            locale: $this->resolveLocale($request),
        );

        try {
            $currency = $paymentField->resolveCurrency($values);
            $quote = $this->calculator->compute(
                validatedData: $values,
                currency: $currency,
                formula: $paymentField->getAmountFormula(),
                amountUsing: $paymentField->getAmountCallback(),
                context: $paymentCtx,
                engineVersion: $this->engineVersion(),
            );
        } catch (InvalidArgumentException) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => [$normalizedField => [$this->translatedMessage('form-builder::validation.payment.amount_invalid', 'The payment amount could not be calculated.')]],
            ], 422);
        }

        return new JsonResponse($quote, 200);
    }

    public function intent(Request $request, string $formKey, string $field): JsonResponse
    {
        $this->reflashSession($request);

        $resolved = $this->resolveField($request, $formKey, $field);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $form, $paymentField, $normalizedField, $effectiveNodes, $authContext] = $resolved;

        $inputValidator = $this->validatorFactory->make($request->all(), [
            'values' => ['required', 'array'],
            'draftId' => ['nullable', 'string', 'max:64'],
            'returnTo' => ['nullable', 'string', 'max:2048'],
        ]);
        if ($inputValidator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $inputValidator->errors()->toArray(),
            ], 422);
        }

        $validatedInput = $inputValidator->validated();
        /** @var array<string, mixed> $values */
        $values = $validatedInput['values'];
        $rawDraftId = isset($validatedInput['draftId']) && is_string($validatedInput['draftId']) && trim($validatedInput['draftId']) !== ''
            ? trim($validatedInput['draftId'])
            : null;
        $rawReturnTo = isset($validatedInput['returnTo']) && is_string($validatedInput['returnTo'])
            ? $validatedInput['returnTo']
            : null;

        // Re-run full form validation excluding the payment field before creating any gateway intent.
        $nodesWithoutPayment = $this->excludePaymentNode($effectiveNodes, $normalizedField, null);
        $validationResult = $this->validator->validate(
            nodes: $nodesWithoutPayment,
            data: $values,
            formId: $form->id(),
            formMessages: $form->messages(),
            context: $authContext,
            isSubmit: true,
            computedVariables: $form->getConfig()->getComputedVariables(),
        );

        $errors = $validationResult['errors'];
        unset($errors[$normalizedField]);
        if ($errors !== []) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $errors,
            ], 422);
        }

        $ownedDraftId = $this->verifyOwnedDraftId($rawDraftId, $form, $context);
        $safeReturnTo = $this->sanitizeReturnTo($rawReturnTo, $request);
        $user = $request->user();
        $paymentCtx = new PaymentContext(
            formKey: $context->formId,
            fieldPath: $normalizedField,
            tenantId: $context->tenantId,
            user: $user instanceof Authenticatable ? $user : null,
            ownerKey: $context->ownerKey,
            contextHash: PaymentService::contextHash($context->idempotencyKey, $normalizedField),
            draftId: $ownedDraftId,
            locale: $this->resolveLocale($request),
        );

        $lockSeconds = 45;
        $rawLock = config('form-builder.payments.intent_lock_seconds', 45);
        if (is_int($rawLock) && $rawLock > 0) {
            $lockSeconds = $rawLock;
        } elseif (is_numeric($rawLock) && (int) $rawLock > 0) {
            $lockSeconds = (int) $rawLock;
        }

        try {
            $result = $this->paymentService->createOrUpdateIntent(
                field: $paymentField,
                formKey: $context->formId,
                formClass: $context->formClass,
                fieldPath: $normalizedField,
                validatedData: $validationResult['data'],
                contextIdempotencyKey: $context->idempotencyKey,
                context: $paymentCtx,
                ownedDraftId: $ownedDraftId,
                returnTo: $safeReturnTo,
                engineVersion: $this->engineVersion(),
                lockSeconds: $lockSeconds,
            );
        } catch (InvalidArgumentException) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => [$normalizedField => [$this->translatedMessage('form-builder::validation.payment.amount_invalid', 'The payment amount could not be calculated.')]],
            ], 422);
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode);
        } catch (Throwable $exception) {
            Log::error('Payment intent creation failed.', [
                'form_key' => $context->formId,
                'field_path' => $normalizedField,
                'tenant_id' => $context->tenantId,
                'exception_class' => $exception::class,
            ]);

            return new JsonResponse([
                'error' => FormErrorCode::PaymentGatewayError->value,
                'code' => FormErrorCode::PaymentGatewayError->value,
                'message' => 'Payments are temporarily unavailable. Your answers are saved.',
            ], 502);
        }

        if ($result['required'] && $paymentField->allowsRedirectMethods()) {
            $returnUrl = $paymentField->signedReturnUrl($context->formId, $result['paymentId']);
            if ($returnUrl !== null) {
                $result['returnUrl'] = $returnUrl;
            }
        }

        return new JsonResponse($result, 200);
    }

    public function returnCallback(Request $request, string $formKey): JsonResponse|RedirectResponse
    {
        // Accept real Stripe redirects that append query params to PaymentField::signedReturnUrl(),
        // as well as URLs whose signature already covers payment_intent.
        $ignoredParams = ['payment_intent', 'payment_intent_client_secret', 'redirect_status'];
        if (! $request->hasValidSignatureWhileIgnoring($ignoredParams) && ! $request->hasValidSignature()) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => 'Invalid or expired payment return signature.',
            ], 403, [
                'Referrer-Policy' => 'no-referrer',
                'Cache-Control' => 'no-store',
            ]);
        }

        $paymentId = $request->query('payment');
        if (! is_string($paymentId) || $paymentId === '') {
            return new RedirectResponse('/', 302, [
                'Referrer-Policy' => 'no-referrer',
                'Cache-Control' => 'no-store',
            ]);
        }

        /** @var FormPayment|null $payment */
        $payment = FormPayment::query()
            ->whereKey($paymentId)
            ->where('form_key', $formKey)
            ->first();

        $target = $this->sanitizeReturnTo($payment?->return_to, $request) ?? '/';
        $separator = str_contains($target, '?') ? '&' : '?';

        $returnedIntent = $request->query('payment_intent');
        if (
            $payment === null
            || (is_string($returnedIntent) && $returnedIntent !== '' && $payment->gateway_intent_id !== null && ! hash_equals($payment->gateway_intent_id, $returnedIntent))
        ) {
            return new RedirectResponse($target.$separator.'fb_payment_error=mismatch', 302, [
                'Referrer-Policy' => 'no-referrer',
                'Cache-Control' => 'no-store',
            ]);
        }

        return new RedirectResponse($target.$separator.'fb_payment='.rawurlencode($payment->id), 302, [
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Validate that a redirect return target is strictly same-origin.
     */
    public function sanitizeReturnTo(?string $candidate, Request $request): ?string
    {
        if ($candidate === null) {
            return null;
        }

        $trimmed = trim($candidate);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $trimmed) === 1) {
            return null;
        }

        if (str_starts_with($trimmed, '/')) {
            return str_starts_with($trimmed, '//') ? null : $trimmed;
        }

        $parsed = parse_url($trimmed);
        $appUrl = config('app.url');
        $origin = parse_url(is_string($appUrl) && $appUrl !== '' ? $appUrl : $request->getSchemeAndHttpHost());

        if (! is_array($parsed) || ! is_array($origin)) {
            return null;
        }

        $candScheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $candHost = strtolower((string) ($parsed['host'] ?? ''));
        $candPort = $parsed['port'] ?? ($candScheme === 'https' ? 443 : 80);

        $origScheme = strtolower((string) ($origin['scheme'] ?? ''));
        $origHost = strtolower((string) ($origin['host'] ?? ''));
        $origPort = $origin['port'] ?? ($origScheme === 'https' ? 443 : 80);

        if ($candScheme === '' || $candHost === '' || ! in_array($candScheme, ['http', 'https'], true)) {
            return null;
        }

        if ($candScheme !== $origScheme || $candHost !== $origHost || $candPort !== $origPort) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @return array{0: ContextTokenPayload, 1: AbstractForm, 2: PaymentField, 3: string, 4: list<NodeContract>, 5: array<string, mixed>}|JsonResponse
     */
    private function resolveField(Request $request, string $formKey, string $field): array|JsonResponse
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'code' => InvalidContextTokenException::ERROR_CODE,
                'message' => 'The form context token is invalid or has expired.',
            ], InvalidContextTokenException::STATUS_CODE);
        }

        $form = $this->resolveForm($request, $formKey, $context);
        if (! $form instanceof AbstractForm) {
            return new JsonResponse([
                'error' => FormErrorCode::FormNotFound->value,
                'code' => FormErrorCode::FormNotFound->value,
                'message' => 'Form not found.',
            ], 404);
        }

        $normalizedField = preg_replace('/\.\d+(?=\.)/', '', $field) ?? $field;
        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
            'tenantId' => $context->tenantId,
            'tenant_id' => $context->tenantId,
            'engine_version' => $this->engineVersion(),
        ];

        $effective = $this->container->make(SchemaSerializer::class)->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );

        $match = $this->findPaymentField($effective['nodes'], $normalizedField, null, $authContext, false);
        if ($match === null) {
            return new JsonResponse([
                'error' => FormErrorCode::UnknownField->value,
                'code' => FormErrorCode::UnknownField->value,
                'message' => 'Payment field not found.',
            ], 404);
        }

        if (! $match['visible']) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => 'You are not allowed to access this field.',
            ], 403);
        }

        return [$context, $form, $match['field'], $normalizedField, $effective['nodes'], $authContext];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array{field: PaymentField, visible: bool}|null
     */
    private function findPaymentField(
        array $nodes,
        string $targetPath,
        ?string $prefix,
        array $authContext,
        bool $ancestorHidden,
    ): ?array {
        foreach ($nodes as $node) {
            $hidden = $ancestorHidden || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);

            if ($node instanceof BlockBuilder) {
                $containerPrefix = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $dataKey = $node->getDataKey();
                foreach ($node->getBlocks() as $block) {
                    $found = $this->findPaymentField(
                        $block->getSchema(),
                        $targetPath,
                        "{$containerPrefix}.{$block->getType()}.{$dataKey}",
                        $authContext,
                        $hidden || ! $block->canBeSeen($authContext),
                    );
                    if ($found !== null) {
                        return $found;
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $found = $this->findPaymentField(
                    [...$node->getChildren(), ...$node->getPivotSchema()],
                    $targetPath,
                    CapabilityAllowlistCollector::joinPath($prefix, $node->getName()),
                    $authContext,
                    $hidden,
                );
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findPaymentField($node->getChildren(), $targetPath, $nextPrefix, $authContext, $hidden);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof PaymentField) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($path === $targetPath) {
                    return ['field' => $node, 'visible' => ! $hidden];
                }
            }
        }

        return null;
    }

    /**
     * Exclude the target payment field so full form validation runs without PaymentSettled.
     *
     * @param  list<NodeContract>  $nodes
     * @return list<NodeContract>
     */
    private function excludePaymentNode(array $nodes, string $targetPath, ?string $prefix): array
    {
        $filtered = [];
        foreach ($nodes as $node) {
            if ($node instanceof PaymentField) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($path === $targetPath) {
                    continue;
                }
            }

            if ($node instanceof BlockBuilder) {
                $containerPrefix = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $dataKey = $node->getDataKey();
                /** @var list<BlockContract> $updatedBlocks */
                $updatedBlocks = [];

                foreach ($node->getBlocks() as $block) {
                    $nextPrefix = "{$containerPrefix}.{$block->getType()}.{$dataKey}";
                    $filteredSchema = $this->excludePaymentNode($block->getSchema(), $targetPath, $nextPrefix);
                    $updatedBlocks[] = $block instanceof Block
                        ? $block->withSchema($filteredSchema)
                        : $this->wrapBlockWithSchema($block, $filteredSchema);
                }

                $filtered[] = $node->withBlocks($updatedBlocks);

                continue;
            }

            if ($node instanceof Repeater) {
                $nextPrefix = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $clone = $node->withChildren($this->excludePaymentNode($node->getChildren(), $targetPath, $nextPrefix));
                $clone->pivotSchema($this->excludePaymentNode($node->getPivotSchema(), $targetPath, $nextPrefix));
                $filtered[] = $clone;

                continue;
            }

            if ($node instanceof AbstractContainer) {
                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;
                $filtered[] = $node->withChildren($this->excludePaymentNode($node->getChildren(), $targetPath, $nextPrefix));

                continue;
            }

            $filtered[] = $node;
        }

        return $filtered;
    }

    /**
     * Wrap custom BlockContract implementations so excluded payment nodes are skipped during /intent validation.
     *
     * @param  list<NodeContract>  $schema
     */
    private function wrapBlockWithSchema(BlockContract $block, array $schema): BlockContract
    {
        return new readonly class($block, $schema) implements BlockContract
        {
            /**
             * @param  list<NodeContract>  $filteredSchema
             */
            public function __construct(
                private BlockContract $inner,
                private array $filteredSchema,
            ) {}

            public function getType(): string
            {
                return $this->inner->getType();
            }

            public function getLabel(): string
            {
                return $this->inner->getLabel();
            }

            public function getDescription(): ?string
            {
                return $this->inner->getDescription();
            }

            public function getIcon(): ?string
            {
                return $this->inner->getIcon();
            }

            public function getMaxInstances(): ?int
            {
                return $this->inner->getMaxInstances();
            }

            public function getVisibleCondition(): ?Condition
            {
                return $this->inner->getVisibleCondition();
            }

            /**
             * @param  array<string, mixed>  $context
             */
            public function canBeSeen(array $context = []): bool
            {
                return $this->inner->canBeSeen($context);
            }

            /**
             * @return list<NodeContract>
             */
            public function getSchema(): array
            {
                return $this->filteredSchema;
            }
        };
    }

    private function verifyOwnedDraftId(?string $draftId, AbstractForm $form, ContextTokenPayload $context): ?string
    {
        if ($draftId === null || $draftId === '' || ! $this->container->bound(DraftManager::class)) {
            return null;
        }

        try {
            $draftManager = $this->container->make(DraftManager::class);
            $driver = $draftManager->driver($form->getConfig()->getDraftDriver());
            $draftKey = new DraftKey(
                formKey: $context->formId,
                ownerKey: $context->ownerKey,
                subjectId: $context->subjectId,
                tenantId: TenantContext::normalize($context->tenantId),
            );

            return $driver->find($draftKey, $draftId) !== null ? $draftId : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveForm(Request $request, string $formKey, ContextTokenPayload $context): ?AbstractForm
    {
        $existing = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if ($existing instanceof AbstractForm) {
            return $existing;
        }

        if ($this->container->bound(FormBuilderRegistry::class)) {
            $registry = $this->container->make(FormBuilderRegistry::class);
            if ($registry->hasForm($formKey)) {
                return $registry->resolve($formKey);
            }
        }

        if (class_exists($context->formClass) && is_subclass_of($context->formClass, AbstractForm::class)) {
            $instance = $this->container->make($context->formClass);

            return $instance instanceof AbstractForm ? $instance : null;
        }

        return null;
    }

    private function engineVersion(): int
    {
        $raw = config('form-builder.logic.engine_version', Engine::VERSION);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : Engine::VERSION);
    }

    private function resolveLocale(Request $request): string
    {
        $header = $request->header('X-Form-Locale');
        if (is_string($header) && preg_match('/\A[A-Za-z]{2,8}(?:[_-][A-Za-z0-9]{1,8}){0,3}\z/', trim($header)) === 1) {
            return trim($header);
        }

        $fallback = trim(app()->getLocale());

        return $fallback !== '' ? $fallback : 'en';
    }

    private function reflashSession(Request $request): void
    {
        if ($request->hasSession()) {
            $session = $request->session();
            if ($session instanceof Store) {
                $session->reflash();
            }
        }
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key ? $translated : $fallback;
    }
}
