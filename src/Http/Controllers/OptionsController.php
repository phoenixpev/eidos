<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Closure;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextTokenPayload;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;

final class OptionsController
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
                'code' => InvalidContextTokenException::ERROR_CODE,
                'message' => 'The form context token is invalid or has expired.',
            ], InvalidContextTokenException::STATUS_CODE);
        }

        $normalizedField = preg_replace('/\.\d+\./', '.', $field) ?? $field;
        $providerClass = $context->allowedProviders[$field]
            ?? $context->allowedProviders[$normalizedField]
            ?? null;

        if ($providerClass === null) {
            return new JsonResponse([
                'error' => 'forbidden_provider',
                'code' => 'forbidden_provider',
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.forbidden_provider',
                    'You are not allowed to query options for this field.',
                ),
            ], 403);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'dependencies' => ['nullable', 'array', 'max:50'],
            'selected' => ['nullable', 'array', 'max:100'],
            'selected.*' => [
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value !== null && ! is_int($value) && ! is_string($value)) {
                        $fail('Each selected value must be a string or integer.');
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
        $search = isset($validated['search']) && is_string($validated['search']) ? $validated['search'] : '';
        $page = isset($validated['page']) && is_numeric($validated['page']) ? max(1, min(10000, (int) $validated['page'])) : 1;
        $perPage = isset($validated['perPage']) && is_numeric($validated['perPage']) ? max(1, min(100, (int) $validated['perPage'])) : 20;

        /** @var array<string, mixed> $dependencies */
        $dependencies = [];
        if (isset($validated['dependencies']) && is_array($validated['dependencies'])) {
            foreach ($validated['dependencies'] as $key => $value) {
                if (is_string($key)) {
                    $dependencies[$key] = $value;
                }
            }
        }

        /** @var list<string|int> $selected */
        $selected = [];
        if (isset($validated['selected']) && is_array($validated['selected'])) {
            foreach ($validated['selected'] as $value) {
                if ((is_int($value) || is_string($value)) && $value !== '') {
                    $selected[] = $value;
                }
            }
        }

        $provider = $this->container->make($providerClass);
        if (! $provider instanceof OptionProviderContract) {
            return new JsonResponse([
                'error' => 'forbidden_provider',
                'code' => 'forbidden_provider',
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.forbidden_provider',
                    'You are not allowed to query options for this field.',
                ),
            ], 403);
        }

        $locale = $this->resolveLocale($request);
        $user = $request->user();
        $optionContext = new OptionContext(
            formId: $context->formId,
            fieldPath: $normalizedField,
            ownerKey: $context->ownerKey,
            subjectId: $context->subjectId,
            dependencies: $dependencies,
            tenantId: $context->tenantId,
            user: $user instanceof Authenticatable ? $user : null,
            meta: [],
            locale: $locale,
        );

        $query = new OptionQuery(
            search: $search,
            page: $page,
            perPage: $perPage,
            dependencies: $dependencies,
            selected: $selected,
            context: $optionContext,
            locale: $locale,
        );

        $collection = $provider->search($query);
        $resolvedSelected = $selected !== []
            ? $provider->resolveSelected($selected, $optionContext)
            : [];

        $payload = $collection->toArray();
        $payload['selected'] = array_map(
            static fn (OptionItem $item): array => $item->toArray(),
            $resolvedSelected,
        );

        return new JsonResponse($payload, 200);
    }

    private function resolveLocale(Request $request): ?string
    {
        $headerLocale = $request->header('X-Form-Locale');
        if (is_string($headerLocale)) {
            $candidate = trim($headerLocale);
            if ($candidate !== '' && preg_match('/^[A-Za-z]{2,8}(?:[_-][A-Za-z0-9]{1,8}){0,3}\z/', $candidate) === 1) {
                return $candidate;
            }
        }

        $fallback = trim(app()->getLocale());

        return $fallback !== '' ? $fallback : null;
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) ? $translated : $fallback;
    }
}
