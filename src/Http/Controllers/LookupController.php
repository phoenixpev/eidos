<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Closure;
use Eidos\Forms\Ai\Exceptions\AiRequestException;
use Eidos\Forms\Contracts\LookupProviderContract;
use Eidos\Forms\DataProviders\LookupContext;
use Eidos\Forms\DataProviders\LookupResult;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextTokenPayload;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;

final class LookupController
{
    public function __construct(
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function __invoke(Request $request, string $formKey, string $field): JsonResponse
    {
        if ($request->hasSession()) {
            $session = $request->session();
            if ($session instanceof Store) {
                // Keep flash data from a concurrent 302 submit intact for the follow-up GET.
                $session->reflash();
            }
        }

        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'message' => 'The form context token is invalid or has expired.',
            ], InvalidContextTokenException::STATUS_CODE);
        }

        $normalizedField = preg_replace('/\.\d+(?=\.)/', '', $field) ?? $field;
        $allowedEntry = $context->allowedLookups[$field]
            ?? $context->allowedLookups[$normalizedField]
            ?? null;

        if ($allowedEntry === null) {
            return new JsonResponse([
                'error' => 'forbidden_lookup',
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.forbidden_lookup',
                    'You are not allowed to run lookups for this field.',
                ),
            ], 403);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'value' => [
                'nullable',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === null) {
                        return;
                    }

                    if (! is_string($value) && ! is_int($value) && ! is_float($value) && ! is_bool($value)) {
                        $fail('The lookup value must be a scalar value.');

                        return;
                    }

                    if (is_float($value) && ! is_finite($value)) {
                        $fail('The lookup value must be a finite number.');

                        return;
                    }

                    if (is_string($value) && mb_strlen($value, 'UTF-8') > 1024) {
                        $fail('The lookup value may not be greater than 1024 characters.');
                    }
                },
            ],
            'dependencies' => [
                'nullable',
                'array',
                'max:50',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === null || ! is_array($value)) {
                        return;
                    }

                    foreach (array_keys($value) as $key) {
                        if (! is_string($key)) {
                            $fail('Dependency keys must be strings.');

                            return;
                        }
                    }
                },
            ],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validated = $validator->validated();
        $lookupValue = $validated['value'] ?? null;

        /** @var array<string, mixed> $dependencies */
        $dependencies = [];
        if (isset($validated['dependencies']) && is_array($validated['dependencies'])) {
            foreach ($validated['dependencies'] as $key => $dependencyValue) {
                if (is_string($key)) {
                    $dependencies[$key] = $dependencyValue;
                }
            }
        }

        $provider = $this->container->make($allowedEntry['provider']);
        if (! $provider instanceof LookupProviderContract) {
            return new JsonResponse([
                'error' => 'forbidden_lookup',
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.forbidden_lookup',
                    'You are not allowed to run lookups for this field.',
                ),
            ], 403);
        }

        $user = $request->user();
        $rawAiConsent = $request->input('aiConsent');
        $aiConsent = $rawAiConsent === true;
        $lookupContext = new LookupContext(
            formId: $context->formId,
            fieldPath: $normalizedField,
            ownerKey: $context->ownerKey,
            subjectId: $context->subjectId,
            dependencies: $dependencies,
            mapsTo: $allowedEntry['mapsTo'],
            tenantId: $context->tenantId,
            user: $user instanceof Authenticatable ? $user : null,
            meta: $aiConsent ? ['aiConsent' => true] : [],
        );

        try {
            $result = $provider->lookup($lookupValue, $lookupContext);
        } catch (AiRequestException $exception) {
            $body = [
                'error' => $exception->errorCode->value,
                'code' => $exception->errorCode->value,
                'message' => $exception->getMessage(),
            ];
            if ($exception->details !== []) {
                $body['details'] = $exception->details;
            }

            return new JsonResponse($body, $exception->statusCode);
        }

        $allowedMap = array_fill_keys($allowedEntry['mapsTo'], true);
        /** @var array<string, mixed> $filteredValues */
        $filteredValues = [];
        foreach ($result->values as $key => $val) {
            if (isset($allowedMap[$key])) {
                $filteredValues[$key] = $val;
            }
        }

        $message = $result->message;
        if (! $result->found && $message === null) {
            $message = $this->translatedMessage(
                'form-builder::form-builder.lookup.not_found',
                'No matching record found.',
            );
        }

        $filtered = new LookupResult(
            values: $filteredValues,
            found: $result->found,
            message: $message,
            meta: $result->meta,
        );

        return new JsonResponse($filtered->toArray(), 200);
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) ? $translated : $fallback;
    }
}
