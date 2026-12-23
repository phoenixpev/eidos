<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Fields\LocationPicker;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Geocode\GeocodeContext;
use Eidos\Forms\Geocode\GeocodeResult;
use Eidos\Forms\Geocode\GeocoderManager;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Log;
use Throwable;

final class GeocodeController
{
    public function __construct(
        private readonly GeocoderManager $manager,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function forward(Request $request, string $formKey, string $field): JsonResponse
    {
        $this->reflashSession($request);

        $resolved = $this->resolveField($request, $formKey, $field);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $locationField, $normalizedField] = $resolved;
        if (! $locationField->isSearchable()) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => 'Geocoding search is not enabled for this field.',
            ], 403);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'query' => ['required', 'string', 'min:3', 'max:'.GeocodeContext::MAX_QUERY_LENGTH],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $geoContext = new GeocodeContext(
            bounds: $locationField->getBounds(),
            locale: $this->resolveLocale($request),
            limit: 5,
            tenantId: $context->tenantId,
            formKey: $context->formId,
            fieldPath: $normalizedField,
        );

        try {
            $results = $this->manager
                ->driver($locationField->getGeocoderDriver())
                ->forward((string) $validator->validated()['query'], $geoContext);
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode);
        } catch (Throwable $exception) {
            Log::error('Geocoder forward lookup failed.', [
                'form_key' => $context->formId,
                'field_path' => $normalizedField,
                'tenant_id' => $context->tenantId,
                'exception_class' => $exception::class,
            ]);

            return $this->geocoderUnavailableResponse();
        }

        $filtered = [];
        foreach ($results as $result) {
            if ($geoContext->withinBounds($result->lat, $result->lng)) {
                $filtered[] = $result->toArray();
            }
            if (count($filtered) >= 5) {
                break;
            }
        }

        return new JsonResponse([
            'data' => $filtered,
        ], 200);
    }

    public function reverse(Request $request, string $formKey, string $field): JsonResponse
    {
        $this->reflashSession($request);

        $resolved = $this->resolveField($request, $formKey, $field);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $locationField, $normalizedField] = $resolved;
        if (! $locationField->shouldReverseGeocode()) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => 'Reverse geocoding is not enabled for this field.',
            ], 403);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validated = $validator->validated();
        $geoContext = new GeocodeContext(
            bounds: $locationField->getBounds(),
            locale: $this->resolveLocale($request),
            limit: 1,
            tenantId: $context->tenantId,
            formKey: $context->formId,
            fieldPath: $normalizedField,
        );

        try {
            $result = $this->manager
                ->driver($locationField->getGeocoderDriver())
                ->reverse((float) $validated['lat'], (float) $validated['lng'], $geoContext);
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode);
        } catch (Throwable $exception) {
            Log::error('Geocoder reverse lookup failed.', [
                'form_key' => $context->formId,
                'field_path' => $normalizedField,
                'tenant_id' => $context->tenantId,
                'exception_class' => $exception::class,
            ]);

            return $this->geocoderUnavailableResponse();
        }

        return new JsonResponse([
            'result' => $result instanceof GeocodeResult ? $result->toArray() : null,
        ], 200);
    }

    /**
     * @return array{0: ContextTokenPayload, 1: LocationPicker, 2: string}|JsonResponse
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

        $match = $this->findLocationField($effective['nodes'], $normalizedField, null, $authContext, false);
        if ($match === null) {
            return new JsonResponse([
                'error' => FormErrorCode::UnknownField->value,
                'code' => FormErrorCode::UnknownField->value,
                'message' => 'Location field not found.',
            ], 404);
        }

        if (! $match['visible']) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => 'You are not allowed to access this field.',
            ], 403);
        }

        return [$context, $match['field'], $normalizedField];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array{field: LocationPicker, visible: bool}|null
     */
    private function findLocationField(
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
                    $found = $this->findLocationField(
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
                $found = $this->findLocationField(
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

                $found = $this->findLocationField($node->getChildren(), $targetPath, $nextPrefix, $authContext, $hidden);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof LocationPicker) {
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

    private function geocoderUnavailableResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::GeocoderUnavailable->value,
            'code' => FormErrorCode::GeocoderUnavailable->value,
            'message' => 'Geocoding is temporarily unavailable.',
        ], 503);
    }
}
