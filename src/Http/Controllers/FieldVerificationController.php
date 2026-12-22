<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Access\Models\FormSubmissionClaim;
use Eidos\Forms\Access\OnePerEmailConstraint;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Validation\RuleCompiler;
use Eidos\Forms\Verification\FieldVerificationConfig;
use Eidos\Forms\Verification\Models\FormVerification;
use Eidos\Forms\Verification\VerificationManager;
use Eidos\Forms\Verification\VerificationService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use ReflectionObject;
use Symfony\Component\HttpFoundation\Response;

final class FieldVerificationController
{
    public function __construct(
        private readonly VerificationService $verification,
        private readonly SchemaSerializer $serializer,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?RuleCompiler $ruleCompiler = null,
        private readonly ?VerificationManager $verificationManager = null,
    ) {}

    public function send(Request $request, string $formKey, string $field): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request, $formKey);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $form] = $resolved;

        $fieldInfo = $this->resolveVerifiedField($request, $form, $context, $field);
        if ($fieldInfo instanceof JsonResponse) {
            return $fieldInfo;
        }

        [$targetField, $matchedPath, $verificationConfig, $effectiveNodes, $authContext] = $fieldInfo;

        $validator = $this->validatorFactory->make($request->all(), [
            'value' => ['required', 'string', 'max:512'],
        ]);

        if ($validator->fails()) {
            $firstMessage = $validator->errors()->first();

            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => $firstMessage !== '' ? $firstMessage : 'The given data was invalid.',
                'details' => [
                    'errors' => $validator->errors()->toArray(),
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, $this->responseHeaders($request));
        }

        $rawValue = $request->input('value');
        $value = is_string($rawValue) ? $rawValue : '';

        // Validate field format rules via RuleCompiler before dispatching any OTP code.
        $state = [];
        PathResolver::set($state, $field, $value);
        $compiled = ($this->ruleCompiler ?? new RuleCompiler)->compile(
            nodes: $effectiveNodes,
            state: $state,
            formId: $context->formId,
            context: $authContext,
        );
        $fieldRules = $compiled['rules'][$field]
            ?? $compiled['rules'][$matchedPath]
            ?? $targetField->getRules($state);

        if ($fieldRules !== []) {
            $formatValidator = $this->validatorFactory->make(
                $state,
                [$field => $fieldRules],
                $compiled['messages'],
                $compiled['attributes'],
            );

            if ($formatValidator->fails()) {
                $firstMessage = $formatValidator->errors()->first();

                return new JsonResponse([
                    'error' => FormErrorCode::ValidationFailed->value,
                    'code' => FormErrorCode::ValidationFailed->value,
                    'message' => $firstMessage !== '' ? $firstMessage : 'The given data was invalid.',
                    'details' => [
                        'reason' => 'target_invalid',
                        'errors' => $formatValidator->errors()->toArray(),
                    ],
                ], Response::HTTP_UNPROCESSABLE_ENTITY, $this->responseHeaders($request));
            }
        }

        $user = $request->user();

        try {
            $result = $this->verification->send(
                formKey: $context->formId,
                tenantId: $context->tenantId,
                field: $targetField,
                fieldPath: $matchedPath,
                rawValue: $value,
                idempotencyKey: $context->idempotencyKey,
                fieldConfig: $verificationConfig,
                sessionId: $request->hasSession() ? $request->session()->getId() : null,
                ip: $request->ip(),
                user: $user instanceof Authenticatable ? $user : null,
                host: $request->getHost(),
            );
        } catch (FormBuilderException $exception) {
            $extra = [];
            if ($exception->statusCode === Response::HTTP_TOO_MANY_REQUESTS) {
                $retryAfter = $exception->details['retryAfter'] ?? null;
                if (is_numeric($retryAfter) && (int) $retryAfter > 0) {
                    $extra['Retry-After'] = (string) (int) $retryAfter;
                }
            }

            return new JsonResponse(
                $exception->toArray(),
                $exception->statusCode,
                $this->responseHeaders($request, $extra),
            );
        }

        $status = $result['status'] === 'verified'
            ? Response::HTTP_OK
            : Response::HTTP_ACCEPTED;

        return new JsonResponse($result, $status, $this->responseHeaders($request));
    }

    public function confirm(Request $request, string $formKey, string $field): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request, $formKey);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $form] = $resolved;

        $fieldInfo = $this->resolveVerifiedField($request, $form, $context, $field);
        if ($fieldInfo instanceof JsonResponse) {
            return $fieldInfo;
        }

        [$targetField, $matchedPath] = $fieldInfo;

        $validator = $this->validatorFactory->make($request->all(), [
            'verificationId' => ['required', 'string', 'max:64'],
            'code' => ['required', 'string', 'max:32'],
            'value' => ['sometimes', 'nullable', 'string', 'max:512'],
        ]);

        if ($validator->fails()) {
            $firstMessage = $validator->errors()->first();

            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => $firstMessage !== '' ? $firstMessage : 'The given data was invalid.',
                'details' => [
                    'errors' => $validator->errors()->toArray(),
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, $this->responseHeaders($request));
        }

        $rawVerificationId = $request->input('verificationId');
        $rawCode = $request->input('code');
        $rawValue = $request->input('value');
        $verificationId = is_string($rawVerificationId) ? trim($rawVerificationId) : '';
        $code = is_string($rawCode) ? trim($rawCode) : '';
        $optionalValue = is_string($rawValue) && trim($rawValue) !== '' ? trim($rawValue) : null;

        $constraint = $this->findMatchingClaimConstraint($form, $matchedPath, $field);
        $alreadySubmittedResolver = null;

        if ($constraint !== null) {
            $alreadySubmittedResolver = function (FormVerification $row) use ($constraint, $context, $targetField, $optionalValue): bool {
                // Only invoke existsForValue() with a client-supplied value after proving ownership via target_hash.
                if ($optionalValue !== null) {
                    $manager = $this->resolveVerificationManager();
                    $normalized = $manager !== null
                        ? $manager->channel($row->channel)->normalize($optionalValue, $targetField)
                        : ($row->channel === 'email' ? mb_strtolower($optionalValue) : $optionalValue);
                    $candidateHash = $this->verification->blindIndex($row->channel, $normalized);

                    if (hash_equals($row->target_hash, $candidateHash)) {
                        return $constraint->existsForValue($context->formId, $context->tenantId, $optionalValue);
                    }
                }

                if ($constraint->getClaimType() !== $row->channel) {
                    return false;
                }

                $scopeHash = ScopeHash::make(
                    TenantContext::normalize($context->tenantId),
                    $context->formId,
                    $constraint->getClaimType(),
                    $row->target_hash,
                );

                return FormSubmissionClaim::query()
                    ->where('scope_hash', $scopeHash)
                    ->exists();
            };
        }

        try {
            $result = $this->verification->confirm(
                verificationId: $verificationId,
                formKey: $context->formId,
                tenantId: $context->tenantId,
                fieldPath: $matchedPath,
                code: $code,
                idempotencyKey: $context->idempotencyKey,
                sessionId: $request->hasSession() ? $request->session()->getId() : null,
                alreadySubmittedResolver: $alreadySubmittedResolver,
            );
        } catch (FormBuilderException $exception) {
            return new JsonResponse(
                $exception->toArray(),
                $exception->statusCode,
                $this->responseHeaders($request),
            );
        }

        return new JsonResponse($result, Response::HTTP_OK, $this->responseHeaders($request));
    }

    /**
     * @return array{0: ContextTokenPayload, 1: AbstractForm}|JsonResponse
     */
    private function resolveContextAndForm(Request $request, string $formKey): array|JsonResponse
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload || ! hash_equals($context->formId, $formKey)) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'code' => InvalidContextTokenException::ERROR_CODE,
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.invalid_context_token',
                    'The form context token is invalid or has expired.',
                ),
            ], InvalidContextTokenException::STATUS_CODE, $this->responseHeaders($request));
        }

        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if (! $form instanceof AbstractForm) {
            $resolved = $this->container->make($context->formClass);
            if (! $resolved instanceof AbstractForm) {
                return new JsonResponse([
                    'error' => InvalidContextTokenException::ERROR_CODE,
                    'code' => InvalidContextTokenException::ERROR_CODE,
                    'message' => $this->translatedMessage(
                        'form-builder::form-builder.errors.invalid_context_token',
                        'The form context token references an invalid form class.',
                    ),
                ], InvalidContextTokenException::STATUS_CODE, $this->responseHeaders($request));
            }

            $form = $resolved;
        }

        return [$context, $form];
    }

    /**
     * @return array{0: FieldContract, 1: string, 2: FieldVerificationConfig, 3: list<NodeContract>, 4: array<string, mixed>}|JsonResponse
     */
    private function resolveVerifiedField(
        Request $request,
        AbstractForm $form,
        ContextTokenPayload $context,
        string $field,
    ): array|JsonResponse {
        if ($field === '' || str_contains($field, '..') || str_contains($field, "\0")) {
            return $this->unknownFieldResponse($request);
        }

        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $effective = $this->serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );

        $normalizedTarget = preg_replace('/\.\d+(?=\.)/', '', $field) ?? $field;
        $found = $this->findEditableField($effective['nodes'], $field, $normalizedTarget, null, $authContext);

        if ($found === null) {
            return $this->unknownFieldResponse($request);
        }

        [$targetField, $matchedPath] = $found;
        $verificationConfig = null;

        if (method_exists($targetField, 'getVerificationConfig')) {
            $candidate = $targetField->getVerificationConfig();
            if ($candidate instanceof FieldVerificationConfig) {
                $verificationConfig = $candidate;
            }
        }

        if ($verificationConfig === null) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'Verification is not enabled for this field.',
                'details' => [
                    'reason' => 'verification_not_enabled',
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, $this->responseHeaders($request));
        }

        return [$targetField, $matchedPath, $verificationConfig, $effective['nodes'], $authContext];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array{0: FieldContract, 1: string}|null
     */
    private function findEditableField(
        array $nodes,
        string $exactPath,
        string $normalizedTarget,
        ?string $prefix,
        array $authContext,
    ): ?array {
        foreach ($nodes as $node) {
            if (! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext) || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $containerPrefix = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $dataKey = $node->getDataKey();
                foreach ($node->getBlocks() as $block) {
                    if (! $block->canBeSeen($authContext)) {
                        continue;
                    }

                    $found = $this->findEditableField(
                        $block->getSchema(),
                        $exactPath,
                        $normalizedTarget,
                        "{$containerPrefix}.{$block->getType()}.{$dataKey}",
                        $authContext,
                    );
                    if ($found !== null) {
                        return $found;
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $nextPrefix = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $found = $this->findEditableField(
                    [...$node->getChildren(), ...$node->getPivotSchema()],
                    $exactPath,
                    $normalizedTarget,
                    $nextPrefix,
                    $authContext,
                );
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findEditableField(
                    $node->getChildren(),
                    $exactPath,
                    $normalizedTarget,
                    $nextPrefix,
                    $authContext,
                );
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($path === $exactPath || $path === $normalizedTarget) {
                    return [$node, $path];
                }
            }
        }

        return null;
    }

    private function findMatchingClaimConstraint(AbstractForm $form, string $matchedPath, string $rawField): ?OnePerEmailConstraint
    {
        $config = $form->getConfig();
        $reflection = new ReflectionObject($config);
        if (! $reflection->hasMethod('getAccessGates')) {
            return null;
        }

        $gates = $reflection->getMethod('getAccessGates')->invoke($config);
        if (! is_array($gates)) {
            return null;
        }

        foreach ($gates as $gate) {
            if (! $gate instanceof OnePerEmailConstraint) {
                continue;
            }

            $constraintField = $gate->getField();
            if ($constraintField === $matchedPath || $constraintField === $rawField) {
                return $gate;
            }
        }

        return null;
    }

    private function resolveVerificationManager(): ?VerificationManager
    {
        if ($this->verificationManager !== null) {
            return $this->verificationManager;
        }

        if ($this->container->bound(VerificationManager::class)) {
            return $this->container->make(VerificationManager::class);
        }

        return null;
    }

    private function unknownFieldResponse(Request $request): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::UnknownField->value,
            'code' => FormErrorCode::UnknownField->value,
            'message' => $this->translatedMessage(
                'form-builder::form-builder.errors.unknown_field',
                'The requested field could not be found.',
            ),
        ], Response::HTTP_NOT_FOUND, $this->responseHeaders($request));
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private function responseHeaders(Request $request, array $extra = []): array
    {
        $headers = [
            'Cache-Control' => 'no-store',
            ...$extra,
        ];

        if ($request->hasSession()) {
            $rawLifetime = $this->container->bound('config')
                ? $this->container->make('config')->get('session.lifetime', 120)
                : 120;
            $minutes = is_int($rawLifetime) && $rawLifetime > 0
                ? $rawLifetime
                : (is_numeric($rawLifetime) && (int) $rawLifetime > 0 ? (int) $rawLifetime : 120);

            $headers['X-Form-Session-Expires'] = CarbonImmutable::now('UTC')
                ->addMinutes($minutes)
                ->toIso8601ZuluString();
        }

        return $headers;
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : $fallback;
    }
}
