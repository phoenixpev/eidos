<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Contracts\CacheableOptionProvider;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\DataProviders\SelectedHydrator;
use Eidos\Forms\Enums\CacheVisibility;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\Store;
use stdClass;
use Throwable;

final class OptionsHydrateController
{
    public function __construct(
        private readonly Container $container,
        private readonly SelectedHydrator $hydrator,
    ) {}

    public function __invoke(Request $request, string $formKey): JsonResponse
    {
        if ($request->hasSession()) {
            $session = $request->session();
            if ($session instanceof Store) {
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

        $form = $this->resolveForm($request, $context);
        if ($form === null) {
            return new JsonResponse([
                'error' => FormErrorCode::FormNotFound->value,
                'code' => FormErrorCode::FormNotFound->value,
                'message' => 'The requested form could not be found.',
            ], 404);
        }

        $outcome = $this->hydrateForForm($request, $context, $form);

        return new JsonResponse($outcome['body'], $outcome['status']);
    }

    /**
     * Execute batched selection hydration for a verified form/context; shared with HeadlessOptionsHydrateController.
     *
     * @return array{status: int, body: array<string, mixed>, errorCode?: FormErrorCode, errorMessage?: string}
     */
    public function hydrateForForm(Request $request, ContextTokenPayload $context, AbstractForm $form): array
    {
        $config = $this->resolveConfig();
        if ($config !== null && $config->get('form-builder.batching.hydrate.enabled', true) === false) {
            return [
                'status' => 200,
                'body' => [
                    'data' => new stdClass,
                    'skipped' => new stdClass,
                ],
            ];
        }

        $maxFields = max(1, $this->readIntConfig($config, 'form-builder.batching.hydrate.max_fields', 50));
        $maxValuesPerField = max(1, $this->readIntConfig($config, 'form-builder.batching.hydrate.max_values_per_field', 200));

        $rawFields = $request->input('fields');
        if (! is_array($rawFields)) {
            return [
                'status' => 422,
                'errorCode' => FormErrorCode::InvalidPayload,
                'errorMessage' => 'The fields payload must be an object keyed by field path.',
                'body' => [
                    'error' => FormErrorCode::InvalidPayload->value,
                    'code' => FormErrorCode::InvalidPayload->value,
                    'message' => 'The fields payload must be an object keyed by field path.',
                ],
            ];
        }

        if (count($rawFields) > $maxFields) {
            return [
                'status' => 422,
                'errorCode' => FormErrorCode::TooManyFields,
                'errorMessage' => "A maximum of {$maxFields} fields may be hydrated per request.",
                'body' => [
                    'error' => FormErrorCode::TooManyFields->value,
                    'code' => FormErrorCode::TooManyFields->value,
                    'message' => "A maximum of {$maxFields} fields may be hydrated per request.",
                    'details' => ['max_fields' => $maxFields],
                ],
            ];
        }

        $rawValues = $request->input('values', []);
        /** @var array<string, mixed> $stateValues */
        $stateValues = is_array($rawValues) ? $this->normalizeStringKeyedArray($rawValues) : [];

        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
            'tenantId' => $context->tenantId,
        ];

        /** @var array<string, array{field: AbstractOptionField, provider: OptionProviderContract, normalizedPath: string}> $authorizedFields */
        $authorizedFields = [];
        $this->collectAuthorizedOptionFields($form->resolvedSchema(), $authContext, null, false, false, $authorizedFields);

        /** @var array<string, string> $skipped */
        $skipped = [];
        /** @var array<string, array{provider: OptionProviderContract, values: list<int|string>, dependencies: array<string, mixed>, fieldPath: string}> $batchRequests */
        $batchRequests = [];

        foreach ($rawFields as $fieldPath => $spec) {
            if (! is_string($fieldPath) || $fieldPath === '') {
                continue;
            }

            if (! is_array($spec)) {
                $skipped[$fieldPath] = 'unknown';

                continue;
            }

            $rawFieldValues = $spec['values'] ?? null;
            if (! is_array($rawFieldValues)) {
                $skipped[$fieldPath] = 'unknown';

                continue;
            }

            if (count($rawFieldValues) > $maxValuesPerField) {
                return [
                    'status' => 422,
                    'errorCode' => FormErrorCode::TooManyValues,
                    'errorMessage' => "A maximum of {$maxValuesPerField} values may be hydrated per field.",
                    'body' => [
                        'error' => FormErrorCode::TooManyValues->value,
                        'code' => FormErrorCode::TooManyValues->value,
                        'message' => "A maximum of {$maxValuesPerField} values may be hydrated per field.",
                        'details' => [
                            'field' => $fieldPath,
                            'max_values_per_field' => $maxValuesPerField,
                        ],
                    ],
                ];
            }

            $normalizedPath = preg_replace('/\.\d+(?=\.|\z)/', '', $fieldPath) ?? $fieldPath;
            $normalizedStarPath = preg_replace('/\.\d+(?=\.|\z)/', '.*', $fieldPath) ?? $fieldPath;

            $match = $authorizedFields[$fieldPath]
                ?? $authorizedFields[$normalizedPath]
                ?? $authorizedFields[$normalizedStarPath]
                ?? null;

            if ($match === null) {
                $skipped[$fieldPath] = 'unknown';

                continue;
            }

            // Enforce token provider allowlist when the field uses a class-string provider.
            $tokenProviderClass = $context->allowedProviders[$fieldPath]
                ?? $context->allowedProviders[$normalizedPath]
                ?? null;
            $declaredProvider = $match['field']->getOptionProvider();
            if (is_string($declaredProvider) && $tokenProviderClass === null) {
                $skipped[$fieldPath] = 'unknown';

                continue;
            }

            $optionField = $match['field'];
            if (! $optionField->isVisible($stateValues, $authContext)) {
                $skipped[$fieldPath] = 'hidden';

                continue;
            }

            $dependencies = $this->extractDependencies($optionField, $stateValues, $fieldPath);
            if ($this->isFetchGated($optionField, $dependencies, $stateValues, $authContext)) {
                $skipped[$fieldPath] = 'fetch_gated';

                continue;
            }

            /** @var list<int|string> $values */
            $values = [];
            foreach ($rawFieldValues as $value) {
                if ((is_int($value) || is_string($value)) && $value !== '') {
                    $values[] = $value;
                }
            }

            $batchRequests[$fieldPath] = [
                'provider' => $match['provider'],
                'values' => $values,
                'dependencies' => $dependencies,
                'fieldPath' => $match['normalizedPath'],
            ];
        }

        $user = $request->user();
        $baseContext = new OptionContext(
            formId: $context->formId,
            fieldPath: null,
            ownerKey: $context->ownerKey,
            subjectId: $context->subjectId,
            dependencies: [],
            tenantId: $context->tenantId,
            user: $user instanceof Authenticatable ? $user : null,
            meta: [],
            locale: $this->resolveLocale($request),
        );

        $hydrated = $this->hydrator->hydrate($batchRequests, $baseContext, $context->formId);

        /** @var array<string, list<array<string, mixed>>> $serializedData */
        $serializedData = [];
        foreach ($hydrated['data'] as $fieldPath => $items) {
            $serializedData[$fieldPath] = array_map(
                static fn (OptionItem $item): array => $item->toArray(),
                $items,
            );
        }

        foreach (array_keys($hydrated['errors']) as $errorFieldPath) {
            $skipped[$errorFieldPath] = 'error';
        }

        return [
            'status' => 200,
            'body' => [
                'data' => $serializedData === [] ? new stdClass : $serializedData,
                'skipped' => $skipped === [] ? new stdClass : $skipped,
            ],
        ];
    }

    /**
     * Opt-in GET transport strictly for `CacheVisibility::Public` option providers.
     * Receives no contextToken, user, or tenantId.
     */
    public function getPublicOptions(Request $request, string $formKey, string $field): Response|JsonResponse
    {
        $config = $this->resolveConfig();
        if ($config === null || $config->get('form-builder.http_cache.options.get_transport', false) !== true) {
            return new JsonResponse([
                'error' => FormErrorCode::FormNotFound->value,
                'code' => FormErrorCode::FormNotFound->value,
                'message' => 'Public GET options transport is disabled.',
            ], 404);
        }

        if (! $this->container->bound(FormBuilderRegistry::class)) {
            return new JsonResponse([
                'error' => FormErrorCode::FormNotFound->value,
                'code' => FormErrorCode::FormNotFound->value,
                'message' => 'The requested form could not be found.',
            ], 404);
        }

        $registry = $this->container->make(FormBuilderRegistry::class);
        if (! $registry instanceof FormBuilderRegistry || ! $registry->hasForm($formKey)) {
            return new JsonResponse([
                'error' => FormErrorCode::FormNotFound->value,
                'code' => FormErrorCode::FormNotFound->value,
                'message' => 'The requested form could not be found.',
            ], 404);
        }

        $form = $registry->resolve($formKey);
        $normalizedField = preg_replace('/\.\d+\./', '.', $field) ?? $field;
        $nodes = $form->resolvedSchema();
        $optionField = $this->findOptionFieldWithoutAuth($nodes, $field, $normalizedField);

        if ($optionField === null) {
            return new JsonResponse([
                'error' => FormErrorCode::UnknownField->value,
                'code' => FormErrorCode::UnknownField->value,
                'message' => 'The requested public option field could not be found.',
            ], 404);
        }

        $provider = $this->instantiateProvider($optionField->getOptionProvider());
        if (! $provider instanceof CacheableOptionProvider) {
            return new JsonResponse([
                'error' => FormErrorCode::FormNotFound->value,
                'code' => FormErrorCode::FormNotFound->value,
                'message' => 'This option provider is not publicly cacheable.',
            ], 404);
        }

        $fieldVisibility = method_exists($optionField, 'getHttpCacheVisibility')
            ? $this->coerceCacheVisibility($optionField->getHttpCacheVisibility())
            : null;
        $fieldMaxAge = method_exists($optionField, 'getHttpCacheMaxAge')
            ? $this->coerceNullableInt($optionField->getHttpCacheMaxAge())
            : null;

        $policy = $this->hydrator->resolveEffectiveCache($provider, $fieldVisibility, $fieldMaxAge);
        if ($policy['visibility'] !== CacheVisibility::Public) {
            return new JsonResponse([
                'error' => FormErrorCode::FormNotFound->value,
                'code' => FormErrorCode::FormNotFound->value,
                'message' => 'This option provider is not publicly cacheable.',
            ], 404);
        }

        if ($this->dependsOnSensitiveField($optionField, $nodes)) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => 'Public GET options transport is disallowed for fields depending on sensitive data.',
            ], 404);
        }

        $search = $request->query('search', '');
        $searchStr = is_string($search) ? mb_substr($search, 0, 255, 'UTF-8') : '';
        $pageRaw = $request->query('page', 1);
        $page = is_numeric($pageRaw) ? max(1, min(10000, (int) $pageRaw)) : 1;
        $perPageRaw = $request->query('perPage', 20);
        $perPage = is_numeric($perPageRaw) ? max(1, min(100, (int) $perPageRaw)) : 20;
        $dependencies = $this->decodeDepsQuery($request->query('deps'));
        $locale = $this->resolveLocale($request);

        // Public providers ALWAYS receive null user and null tenantId.
        $publicContext = new OptionContext(
            formId: $form->id(),
            fieldPath: $normalizedField,
            ownerKey: null,
            subjectId: null,
            dependencies: $dependencies,
            tenantId: null,
            user: null,
            meta: [],
            locale: $locale,
        );

        $query = new OptionQuery(
            search: $searchStr,
            page: $page,
            perPage: $perPage,
            dependencies: $dependencies,
            selected: [],
            context: $publicContext,
            locale: $locale,
        );

        $cacheControl = 'public, max-age='.$policy['maxAge'];
        $ifNoneMatch = $request->header('If-None-Match');
        $providerStamp = $provider->etag($query);

        if ($providerStamp !== null) {
            $etag = SelectedHydrator::computeEtag(
                provider: $provider,
                query: $query,
                versionOrBodyHash: $providerStamp,
                locale: $locale,
                tenantId: null,
                visibility: CacheVisibility::Public,
                userId: null,
            );

            if (SelectedHydrator::etagMatches(is_string($ifNoneMatch) ? $ifNoneMatch : null, $etag)) {
                return new Response('', 304, [
                    'ETag' => $etag,
                    'Cache-Control' => $cacheControl,
                ]);
            }

            $payload = $provider->search($query)->toArray();

            return new JsonResponse($payload, 200, [
                'ETag' => $etag,
                'Cache-Control' => $cacheControl,
            ]);
        }

        $payload = $provider->search($query)->toArray();
        $bodyHash = hash('sha256', SelectedHydrator::canonicalJson($payload));
        $etag = SelectedHydrator::computeEtag(
            provider: $provider,
            query: $query,
            versionOrBodyHash: $bodyHash,
            locale: $locale,
            tenantId: null,
            visibility: CacheVisibility::Public,
            userId: null,
        );

        if (SelectedHydrator::etagMatches(is_string($ifNoneMatch) ? $ifNoneMatch : null, $etag)) {
            return new Response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => $cacheControl,
            ]);
        }

        return new JsonResponse($payload, 200, [
            'ETag' => $etag,
            'Cache-Control' => $cacheControl,
        ]);
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, array{field: AbstractOptionField, provider: OptionProviderContract, normalizedPath: string}>  $collected
     */
    private function collectAuthorizedOptionFields(
        array $nodes,
        array $authContext,
        ?string $prefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        array &$collected,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);

            if ($node instanceof ContainerContract) {
                $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);

                if ($node instanceof BlockBuilder) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    foreach ($node->getBlocks() as $block) {
                        $this->collectAuthorizedOptionFields(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            prefix: "{$containerPath}.{$block->getType()}.{$node->getDataKey()}",
                            ancestorCannotSee: $cannotSee || ! $block->canBeSeen($authContext),
                            ancestorCannotEdit: $cannotEdit,
                            collected: $collected,
                        );
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    $this->collectAuthorizedOptionFields(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        authContext: $authContext,
                        prefix: $containerPath,
                        ancestorCannotSee: $cannotSee,
                        ancestorCannotEdit: $cannotEdit,
                        collected: $collected,
                    );

                    continue;
                }

                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectAuthorizedOptionFields(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    prefix: $nextPrefix,
                    ancestorCannotSee: $cannotSee,
                    ancestorCannotEdit: $cannotEdit,
                    collected: $collected,
                );

                continue;
            }

            if (! $node instanceof FieldContract || ! $node instanceof AbstractOptionField) {
                continue;
            }

            $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);
            if ($cannotSee || $cannotEdit) {
                continue;
            }

            $provider = $this->instantiateProvider($node->getOptionProvider());
            if ($provider === null) {
                continue;
            }

            $trackingPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            $explicitPath = $node->getPath();

            $collected[$trackingPath] = [
                'field' => $node,
                'provider' => $provider,
                'normalizedPath' => $trackingPath,
            ];

            if ($explicitPath !== '' && $explicitPath !== $trackingPath) {
                $collected[$explicitPath] = [
                    'field' => $node,
                    'provider' => $provider,
                    'normalizedPath' => $explicitPath,
                ];
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function findOptionFieldWithoutAuth(
        array $nodes,
        string $rawField,
        string $normalizedField,
        ?string $prefix = null,
    ): ?AbstractOptionField {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                if ($node instanceof BlockBuilder) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    foreach ($node->getBlocks() as $block) {
                        $found = $this->findOptionFieldWithoutAuth(
                            $block->getSchema(),
                            $rawField,
                            $normalizedField,
                            "{$containerPath}.{$block->getType()}.{$node->getDataKey()}",
                        );
                        if ($found !== null) {
                            return $found;
                        }
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    $found = $this->findOptionFieldWithoutAuth(
                        [...$node->getChildren(), ...$node->getPivotSchema()],
                        $rawField,
                        $normalizedField,
                        $containerPath,
                    );
                    if ($found !== null) {
                        return $found;
                    }

                    continue;
                }

                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findOptionFieldWithoutAuth($node->getChildren(), $rawField, $normalizedField, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if (! $node instanceof AbstractOptionField) {
                continue;
            }

            $trackingPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            $explicitPath = $node->getPath();

            if (
                $trackingPath === $rawField
                || $trackingPath === $normalizedField
                || ($explicitPath !== '' && ($explicitPath === $rawField || $explicitPath === $normalizedField))
            ) {
                return $node;
            }
        }

        return null;
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function dependsOnSensitiveField(AbstractOptionField $target, array $nodes): bool
    {
        $dependsOn = $target->getDependsOn();
        if ($dependsOn === []) {
            return false;
        }

        /** @var array<string, true> $sensitive */
        $sensitive = [];
        $this->collectSensitiveFieldNames($nodes, null, $sensitive);

        foreach ($dependsOn as $depPath) {
            $trimmed = str_starts_with($depPath, '$.') ? substr($depPath, 2) : $depPath;
            $trimmed = preg_replace('/^(?:\.\.\/)+/', '', $trimmed) ?? $trimmed;
            $normalizedDep = preg_replace('/\.\d+(?=\.|\z)/', '', $trimmed) ?? $trimmed;
            $segments = explode('.', $normalizedDep);
            $leaf = end($segments);

            if (
                isset($sensitive[$depPath])
                || isset($sensitive[$trimmed])
                || isset($sensitive[$normalizedDep])
                || ($leaf !== false && $leaf !== '' && isset($sensitive[$leaf]))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, true>  $sensitive
     */
    private function collectSensitiveFieldNames(array $nodes, ?string $prefix, array &$sensitive): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $nextPrefix = $node instanceof Repeater || $node instanceof BlockBuilder
                    ? CapabilityAllowlistCollector::joinPath($prefix, $node->getName())
                    : (($node->getPrefix() !== null && $node->getPrefix() !== '')
                        ? CapabilityAllowlistCollector::joinPath($prefix, $node->getPrefix())
                        : $prefix);

                if ($node instanceof BlockBuilder) {
                    foreach ($node->getBlocks() as $block) {
                        $this->collectSensitiveFieldNames($block->getSchema(), $nextPrefix, $sensitive);
                    }

                    continue;
                }

                $this->collectSensitiveFieldNames($node->getChildren(), $nextPrefix, $sensitive);

                continue;
            }

            if (! $node instanceof AbstractField) {
                continue;
            }

            if ($node->isSensitive() || $node->isEncrypted() || $node->isRedacted() || $node->hasPii()) {
                $trackingPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $sensitive[$trackingPath] = true;
                $sensitive[$node->getName()] = true;
                if ($node->getPath() !== '') {
                    $sensitive[$node->getPath()] = true;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $stateValues
     * @return array<string, mixed>
     */
    private function extractDependencies(AbstractOptionField $field, array $stateValues, string $fieldPath): array
    {
        $dependencies = [];
        $frames = $this->buildRowFrames($stateValues, $fieldPath);

        foreach ($field->getDependsOn() as $depPath) {
            $dependencies[$depPath] = PathResolver::resolve($stateValues, $depPath, $frames);
        }

        return $dependencies;
    }

    /**
     * @param  array<string, mixed>  $dependencies
     * @param  array<string, mixed>  $stateValues
     * @param  array<string, mixed>  $authContext
     */
    private function isFetchGated(
        AbstractOptionField $field,
        array $dependencies,
        array $stateValues,
        array $authContext,
    ): bool {
        if (! method_exists($field, 'shouldFetchOptions')) {
            return false;
        }

        try {
            return $field->shouldFetchOptions($stateValues, $dependencies, $authContext) === false;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @param  array<string, mixed>  $stateValues
     * @return list<array<string, mixed>>
     */
    private function buildRowFrames(array $stateValues, string $fieldPath): array
    {
        $segments = explode('.', $fieldPath);
        $frames = [];
        $cursor = $stateValues;

        for ($i = 0, $limit = count($segments) - 1; $i < $limit; $i++) {
            $segment = $segments[$i];
            if (! array_key_exists($segment, $cursor) && ctype_digit($segment) && array_key_exists((int) $segment, $cursor)) {
                $next = $cursor[(int) $segment];
            } elseif (array_key_exists($segment, $cursor)) {
                $next = $cursor[$segment];
            } else {
                break;
            }

            if (! is_array($next)) {
                break;
            }

            if (ctype_digit($segment)) {
                $frames[] = $this->normalizeStringKeyedArray($next);
            }

            $cursor = $next;
        }

        return $frames;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeDepsQuery(mixed $rawDeps): array
    {
        if (! is_string($rawDeps) || trim($rawDeps) === '') {
            return [];
        }

        $decodedBase64 = base64_decode(strtr(trim($rawDeps), '-_', '+/'), true);
        if ($decodedBase64 === false || $decodedBase64 === '') {
            return [];
        }

        try {
            $parsed = json_decode($decodedBase64, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($parsed) ? $this->normalizeStringKeyedArray($parsed) : [];
    }

    private function instantiateProvider(OptionProviderContract|string|null $provider): ?OptionProviderContract
    {
        if ($provider === null) {
            return null;
        }

        if ($provider instanceof OptionProviderContract) {
            return $provider;
        }

        if (! class_exists($provider) || ! is_a($provider, OptionProviderContract::class, true)) {
            return null;
        }

        $resolved = $this->container->make($provider);

        return $resolved instanceof OptionProviderContract ? $resolved : null;
    }

    private function resolveForm(Request $request, ContextTokenPayload $context): ?AbstractForm
    {
        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if (! $form instanceof AbstractForm) {
            if (! class_exists($context->formClass) || ! is_subclass_of($context->formClass, AbstractForm::class)) {
                return null;
            }

            $resolved = $this->container->make($context->formClass);
            if (! $resolved instanceof AbstractForm) {
                return null;
            }

            $form = $resolved;
        }

        if (
            $form->getRecord() === null
            && $context->subjectType !== null
            && $context->subjectId !== null
            && class_exists($context->subjectType)
            && is_subclass_of($context->subjectType, Model::class)
        ) {
            /** @var class-string<Model> $subjectClass */
            $subjectClass = $context->subjectType;
            $record = $subjectClass::query()->find($context->subjectId);
            if ($record instanceof Model) {
                $form->forRecord($record);
            }
        }

        return $form;
    }

    private function coerceCacheVisibility(mixed $value): ?CacheVisibility
    {
        if ($value instanceof CacheVisibility) {
            return $value;
        }

        if (is_string($value)) {
            return CacheVisibility::tryFrom($value);
        }

        return null;
    }

    private function coerceNullableInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : null);
    }

    private function resolveLocale(Request $request): ?string
    {
        $headerLocale = $request->header('X-Form-Locale');
        if (is_string($headerLocale)) {
            $candidate = trim($headerLocale);
            if ($candidate !== '' && preg_match('/\A[A-Za-z]{2,8}(?:[_-][A-Za-z0-9]{1,8}){0,3}\z/', $candidate) === 1) {
                return $candidate;
            }
        }

        $fallback = trim(app()->getLocale());

        return $fallback !== '' ? $fallback : null;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeStringKeyedArray(array $input): array
    {
        /** @var array<string, mixed> $out */
        $out = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private function resolveConfig(): ?ConfigRepository
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $config = $this->container->make('config');

        return $config instanceof ConfigRepository ? $config : null;
    }

    private function readIntConfig(?ConfigRepository $config, string $key, int $default): int
    {
        $raw = $config?->get($key, $default);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : $default);
    }
}
