<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Closure;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\TreeOptionProviderContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\DataProviders\TreeOptionItem;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\MorphToSelect;
use Eidos\Forms\Fields\RichText;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\Eloquent\Model;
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

        $validator = $this->validatorFactory->make($request->all(), [
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'dependencies' => ['nullable', 'array', 'max:50'],
            'mode' => ['nullable', 'string', 'in:children,search'],
            'parent' => [
                'nullable',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === null) {
                        return;
                    }

                    if (! is_int($value) && ! is_string($value)) {
                        $fail('The parent value must be a string or integer.');

                        return;
                    }

                    if (is_string($value) && mb_strlen($value, 'UTF-8') > 191) {
                        $fail('The parent value may not be greater than 191 characters.');
                    }
                },
            ],
            'type' => ['nullable', 'string', 'max:255'],
            'selected' => ['nullable', 'array', 'max:100'],
            'selected.*' => [
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value !== null && ! is_int($value) && ! is_string($value)) {
                        $fail('Each selected value must be a string or integer.');
                    }
                },
            ],
        ]);

        // Keep legacy 403 ordering for unauthorized fields before surfacing validation errors on unknown fields.
        $provider = null;
        $resolvedMorphTypeKey = null;
        if ($providerClass !== null) {
            $resolved = $this->container->make($providerClass);
            if (! $resolved instanceof OptionProviderContract) {
                return $this->forbiddenProviderResponse();
            }
            $provider = $resolved;
        } else {
            $rawType = $request->input('type');
            $typeParam = is_string($rawType) ? $rawType : null;
            $liveResolution = $this->resolveProviderFromLiveForm($request, $context, $field, $normalizedField, $typeParam);

            if ($liveResolution instanceof JsonResponse) {
                return $liveResolution;
            }

            if ($liveResolution === null) {
                return $this->forbiddenProviderResponse();
            }

            $provider = $liveResolution['provider'];
            $resolvedMorphTypeKey = $liveResolution['morphType'];
        }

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
        $mode = isset($validated['mode']) && is_string($validated['mode']) ? $validated['mode'] : null;

        $parent = null;
        if (array_key_exists('parent', $validated) && $validated['parent'] !== null && $validated['parent'] !== '') {
            if (is_int($validated['parent']) || is_string($validated['parent'])) {
                $parent = $validated['parent'];
            }
        }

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

        if ($mode === 'children') {
            if (! $provider instanceof TreeOptionProviderContract) {
                return new JsonResponse([
                    'error' => FormErrorCode::ValidationFailed->value,
                    'code' => FormErrorCode::ValidationFailed->value,
                    'message' => 'The option provider for this field does not support tree children loading.',
                ], 422);
            }

            $collection = $provider->children($parent, $optionContext);
        } else {
            $query = new OptionQuery(
                search: $search,
                page: $page,
                perPage: $perPage,
                dependencies: $dependencies,
                selected: $selected,
                context: $optionContext,
                locale: $locale,
                mode: $mode,
                parent: $parent,
                type: $resolvedMorphTypeKey,
            );

            $collection = $provider->search($query);
        }
        $resolvedSelected = $selected !== []
            ? $provider->resolveSelected($selected, $optionContext)
            : [];

        $payload = $collection->toArray();
        if ($provider instanceof TreeOptionProviderContract) {
            $payload['data'] = array_map(
                static fn (OptionItem $item): array => TreeOptionItem::fromOptionItem($item)->toArray(),
                $collection->items,
            );
            $payload['selected'] = array_map(
                static fn (OptionItem $item): array => TreeOptionItem::fromOptionItem($item)->toArray(),
                $resolvedSelected,
            );
        } else {
            $payload['selected'] = array_map(
                static fn (OptionItem $item): array => $item->toArray(),
                $resolvedSelected,
            );
        }

        return new JsonResponse($payload, 200);
    }

    /**
     * Rebuild the form from verified `$context->formClass` for instance option providers and MorphToSelect fields.
     *
     * @return array{provider: OptionProviderContract, morphType: string|null}|JsonResponse|null
     */
    private function resolveProviderFromLiveForm(
        Request $request,
        ContextTokenPayload $context,
        string $rawField,
        string $normalizedField,
        ?string $typeParam,
    ): array|JsonResponse|null {
        $form = $this->resolveForm($request, $context);
        if ($form === null) {
            return null;
        }

        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
            'tenantId' => $context->tenantId,
        ];

        $match = $this->findAuthorizedField($form->resolvedSchema(), $authContext, $rawField, $normalizedField);
        if ($match === null) {
            return null;
        }

        $matchedField = $match['field'];
        if ($match['isMentions']) {
            if (! $matchedField instanceof RichText) {
                return null;
            }

            $mentionsProvider = $matchedField->getMentionsProvider();
            $resolvedMentions = $this->instantiateProvider($mentionsProvider);

            return $resolvedMentions !== null
                ? ['provider' => $resolvedMentions, 'morphType' => null]
                : null;
        }

        if ($matchedField instanceof MorphToSelect) {
            if ($typeParam === null || trim($typeParam) === '') {
                return $this->morphTypeInvalidResponse();
            }

            $resolvedType = $matchedField->resolveType(trim($typeParam), $authContext, onlyVisible: true);
            if ($resolvedType === null) {
                return $this->morphTypeInvalidResponse();
            }

            $resolvedProvider = $this->instantiateProvider($resolvedType->getProvider());
            if ($resolvedProvider === null) {
                return null;
            }

            return [
                'provider' => $resolvedProvider,
                'morphType' => $resolvedType->getMorphKey(),
            ];
        }

        if (! $matchedField instanceof AbstractOptionField) {
            return null;
        }

        $resolvedProvider = $this->instantiateProvider($matchedField->getOptionProvider());

        return $resolvedProvider !== null
            ? ['provider' => $resolvedProvider, 'morphType' => null]
            : null;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array{field: FieldContract, isMentions: bool}|null
     */
    private function findAuthorizedField(
        array $nodes,
        array $authContext,
        string $rawField,
        string $normalizedField,
        ?string $prefix = null,
        bool $ancestorCannotSee = false,
        bool $ancestorCannotEdit = false,
    ): ?array {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);

            if ($node instanceof ContainerContract) {
                $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);

                if ($node instanceof BlockBuilder) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    $dataKey = $node->getDataKey();

                    foreach ($node->getBlocks() as $block) {
                        $found = $this->findAuthorizedField(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            rawField: $rawField,
                            normalizedField: $normalizedField,
                            prefix: "{$containerPath}.{$block->getType()}.{$dataKey}",
                            ancestorCannotSee: $cannotSee || ! $block->canBeSeen($authContext),
                            ancestorCannotEdit: $cannotEdit,
                        );
                        if ($found !== null) {
                            return $found;
                        }
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    $found = $this->findAuthorizedField(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        authContext: $authContext,
                        rawField: $rawField,
                        normalizedField: $normalizedField,
                        prefix: $containerPath,
                        ancestorCannotSee: $cannotSee,
                        ancestorCannotEdit: $cannotEdit,
                    );
                    if ($found !== null) {
                        return $found;
                    }

                    continue;
                }

                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findAuthorizedField(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    rawField: $rawField,
                    normalizedField: $normalizedField,
                    prefix: $nextPrefix,
                    ancestorCannotSee: $cannotSee,
                    ancestorCannotEdit: $cannotEdit,
                );
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $trackingPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            $explicitPath = $node->getPath();
            $mentionsPath = "{$trackingPath}.__mentions";

            $matchesField = $trackingPath === $rawField
                || $trackingPath === $normalizedField
                || ($explicitPath !== '' && ($explicitPath === $rawField || $explicitPath === $normalizedField));
            $matchesMentions = $mentionsPath === $rawField || $mentionsPath === $normalizedField;

            if (! $matchesField && ! $matchesMentions) {
                continue;
            }

            $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);
            if ($cannotSee || $cannotEdit) {
                return null;
            }

            return [
                'field' => $node,
                'isMentions' => $matchesMentions,
            ];
        }

        return null;
    }

    /**
     * @param  OptionProviderContract|string|null  $provider
     */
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

    private function forbiddenProviderResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => 'forbidden_provider',
            'code' => 'forbidden_provider',
            'message' => $this->translatedMessage(
                'form-builder::form-builder.errors.forbidden_provider',
                'You are not allowed to query options for this field.',
            ),
        ], 403);
    }

    private function morphTypeInvalidResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::MorphTypeInvalid->value,
            'code' => FormErrorCode::MorphTypeInvalid->value,
            'message' => $this->translatedMessage(
                'form-builder::validation.morph.invalid_type',
                'The selected type is not valid.',
            ),
        ], 422);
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
