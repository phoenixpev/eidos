<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Ai;

use Eidos\Forms\Ai\AiClassifier;
use Eidos\Forms\Ai\Exceptions\AiRequestException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ClassifyController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly AiClassifier $classifier,
        private readonly FormBuilderRegistry $registry,
        private readonly ValidatorFactory $validatorFactory,
        private readonly TenantContext $tenantContext,
    ) {}

    public function __invoke(Request $request, string $formKey, string $field): JsonResponse
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return $this->error(
                FormErrorCode::InvalidContextToken,
                'The form context token is invalid or has expired.',
                403,
            );
        }

        if ($context->purpose === 'preview') {
            return $this->error(
                FormErrorCode::PreviewTokenReadOnly,
                'Preview tokens are read-only and cannot access AI endpoints.',
                403,
            );
        }

        if (! $this->registry->hasForm($formKey)) {
            return $this->error(
                FormErrorCode::FormNotFound,
                'The requested form does not exist.',
                404,
            );
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'values' => ['required', 'array', 'max:50'],
            'dependencies' => ['nullable', 'array', 'max:50'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'code' => FormErrorCode::ValidationFailed->value,
                'details' => ['errors' => $validator->errors()->toArray()],
            ], 422, self::SECURITY_HEADERS);
        }

        $validated = $validator->validated();
        /** @var array<string, mixed> $values */
        $values = is_array($validated['values'] ?? null) ? $validated['values'] : [];
        /** @var array<string, mixed> $dependencies */
        $dependencies = is_array($validated['dependencies'] ?? null) ? $validated['dependencies'] : [];

        $form = $this->registry->resolve($formKey);
        $user = $request->user();
        $tenantId = $this->tenantContext->resolveNormalized($request, enforceStrict: false);

        try {
            $result = $this->classifier->classify(
                form: $form,
                fieldPath: $field,
                values: $values,
                dependencies: $dependencies,
                user: $user instanceof Authenticatable ? $user : null,
                tenantId: $tenantId,
                ownerKey: $context->ownerKey,
                locale: app()->getLocale(),
            );
        } catch (AiRequestException $exception) {
            return $this->error(
                $exception->errorCode,
                $exception->getMessage(),
                $exception->statusCode,
                $exception->details,
            );
        }

        return new JsonResponse($result, 200, self::SECURITY_HEADERS);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function error(FormErrorCode $code, string $message, int $status, array $details = []): JsonResponse
    {
        $payload = [
            'message' => $message,
            'code' => $code->value,
        ];

        if ($details !== []) {
            $payload['details'] = $details;
        }

        return new JsonResponse($payload, $status, self::SECURITY_HEADERS);
    }
}
