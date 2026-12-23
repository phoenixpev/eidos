<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Address\AddressProviderManager;
use Eidos\Forms\Address\AddressQuery;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\DataProviders\AddressLookupProvider;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\Events\AddressRetrieved;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Fields\AddressSearch;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AddressLookupController
{
    private const string UUID_V4_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i';

    public function __construct(
        private readonly AddressProviderManager $manager,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function suggest(Request $request, string $formKey, string $field): JsonResponse
    {
        $this->reflashSession($request);

        $resolved = $this->resolveField($request, $formKey, $field);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $addressField, $normalizedField] = $resolved;

        $validator = $this->validatorFactory->make($request->all(), [
            'query' => ['nullable', 'string', 'max:'.AddressQuery::MAX_TEXT_LENGTH],
            'container' => ['nullable', 'string', 'max:255'],
            'sessionToken' => ['nullable', 'string', 'regex:'.self::UUID_V4_PATTERN],
            'biasCountry' => ['nullable', 'string', 'regex:/\A[A-Za-z]{2}\z/'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validated = $validator->validated();
        $queryText = isset($validated['query']) && is_string($validated['query']) ? $validated['query'] : '';
        $containerId = isset($validated['container']) && is_string($validated['container']) && trim($validated['container']) !== ''
            ? trim($validated['container'])
            : null;

        if ($containerId === null && mb_strlen(trim($queryText), 'UTF-8') < 1) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => ['query' => ['Enter at least 1 character to search.']],
            ], 422);
        }

        $locale = $this->resolveLocale($request);
        $user = $request->user();
        $query = new AddressQuery(
            text: $queryText,
            sessionToken: isset($validated['sessionToken']) && is_string($validated['sessionToken']) ? $validated['sessionToken'] : null,
            countries: $addressField->getCountries(),
            biasCountry: isset($validated['biasCountry']) && is_string($validated['biasCountry']) ? strtoupper($validated['biasCountry']) : null,
            locale: $locale,
            context: new OptionContext(
                formId: $context->formId,
                fieldPath: $normalizedField,
                ownerKey: $context->ownerKey,
                subjectId: $context->subjectId,
                tenantId: $context->tenantId,
                user: $user instanceof Authenticatable ? $user : null,
                locale: $locale,
            ),
            types: $addressField->getTypes(),
        );

        try {
            $provider = $this->manager->driver($addressField->getProvider());
            $suggestions = $containerId !== null
                ? $provider->expand($containerId, $query)
                : $provider->suggest($query);
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode);
        } catch (Throwable $exception) {
            Log::error('Address lookup suggest failed.', [
                'form_key' => $context->formId,
                'field_path' => $normalizedField,
                'tenant_id' => $context->tenantId,
                'exception_class' => $exception::class,
            ]);

            return $this->providerUnavailableResponse();
        }

        return new JsonResponse([
            'data' => $suggestions->toArray(),
        ], 200);
    }

    public function retrieve(Request $request, string $formKey, string $field): JsonResponse
    {
        $this->reflashSession($request);

        $resolved = $this->resolveField($request, $formKey, $field);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $addressField, $normalizedField, $effectiveNodes, $authContext] = $resolved;

        $validator = $this->validatorFactory->make($request->all(), [
            'id' => ['required', 'string', 'max:255'],
            'sessionToken' => ['nullable', 'string', 'regex:'.self::UUID_V4_PATTERN],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validated = $validator->validated();
        $id = (string) $validated['id'];
        $locale = $this->resolveLocale($request);
        $user = $request->user();

        $query = new AddressQuery(
            text: '',
            sessionToken: isset($validated['sessionToken']) && is_string($validated['sessionToken']) ? $validated['sessionToken'] : null,
            countries: $addressField->getCountries(),
            locale: $locale,
            context: new OptionContext(
                formId: $context->formId,
                fieldPath: $normalizedField,
                ownerKey: $context->ownerKey,
                subjectId: $context->subjectId,
                tenantId: $context->tenantId,
                user: $user instanceof Authenticatable ? $user : null,
                locale: $locale,
            ),
            types: $addressField->getTypes(),
        );

        try {
            $provider = $this->manager->driver($addressField->getProvider());
            $address = $provider->retrieve($id, $query);
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode);
        } catch (Throwable $exception) {
            Log::error('Address lookup retrieve failed.', [
                'form_key' => $context->formId,
                'field_path' => $normalizedField,
                'tenant_id' => $context->tenantId,
                'exception_class' => $exception::class,
            ]);

            return $this->providerUnavailableResponse();
        }

        $collected = CapabilityAllowlistCollector::collect($effectiveNodes, $authContext);
        $editability = $collected['fieldEditability'];

        $partMap = $addressField->getPartMap() !== []
            ? $addressField->getPartMap()
            : AddressLookupProvider::defaultPartMap();

        $prefix = '';
        $lastDot = strrpos($normalizedField, '.');
        if ($lastDot !== false) {
            $prefix = substr($normalizedField, 0, $lastDot + 1);
        }

        $values = [];
        foreach ($partMap as $fieldName => $part) {
            $fullPath = $prefix.$fieldName;
            // Filter values strictly by server-side canSee and canEdit editability map.
            if (! ($editability[$fullPath] ?? false)) {
                continue;
            }
            $values[$fullPath] = $address->part($part);
        }

        event(new AddressRetrieved(
            formKey: $context->formId,
            fieldPath: $normalizedField,
            provider: $address->provider !== '' ? $address->provider : ($addressField->getProvider() ?? $this->manager->getDefaultDriver()),
            country: $address->countryCode,
            tenantId: $context->tenantId,
        ));

        return new JsonResponse([
            'address' => $address->toArray(),
            'values' => $values,
        ], 200);
    }

    /**
     * @return array{0: ContextTokenPayload, 1: AddressSearch, 2: string, 3: list<NodeContract>, 4: array<string, mixed>}|JsonResponse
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
        ];

        $effective = $this->container->make(SchemaSerializer::class)->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );

        $match = $this->findAddressField($effective['nodes'], $normalizedField, null, $authContext, false);
        if ($match === null) {
            return new JsonResponse([
                'error' => FormErrorCode::UnknownField->value,
                'code' => FormErrorCode::UnknownField->value,
                'message' => 'Address search field not found.',
            ], 404);
        }

        if (! $match['visible']) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => 'You are not allowed to access this field.',
            ], 403);
        }

        return [$context, $match['field'], $normalizedField, $effective['nodes'], $authContext];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array{field: AddressSearch, visible: bool}|null
     */
    private function findAddressField(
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
                    $found = $this->findAddressField(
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
                $found = $this->findAddressField(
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

                $found = $this->findAddressField($node->getChildren(), $targetPath, $nextPrefix, $authContext, $hidden);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof AddressSearch) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($path === $targetPath) {
                    return ['field' => $node, 'visible' => ! $hidden];
                }
            }
        }

        return null;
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

    private function providerUnavailableResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::AddressProviderUnavailable->value,
            'code' => FormErrorCode::AddressProviderUnavailable->value,
            'message' => 'Address search is unavailable. Enter your address manually.',
        ], 503);
    }
}
