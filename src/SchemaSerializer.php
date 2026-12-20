<?php

declare(strict_types=1);

namespace Eidos\Forms;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Persistence\OptimisticLockGuard;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use stdClass;

final class SchemaSerializer
{
    private const CLIENT_ONLY_AUTOSAVE_DRIVERS = ['local_storage', 'session_storage', 'null'];

    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Serialize an AbstractForm into the canonical Phase 1 camelCase JSON schema.
     *
     * @param array<string, mixed>|null $draftOverrideValues
     * @return array<string, mixed>
     */
    public function serialize(
        AbstractForm $form,
        ?Request $request = null,
        ?string $activeDraftId = null,
        ?array $draftOverrideValues = null,
    ): array {
        $config = $form->getConfig();
        $formId = $form->id();
        $routePrefix = trim($config->getRoutePrefix(), '/');
        $subject = $form->getRecord();
        $subjectType = $subject !== null ? $subject::class : null;
        $rawSubjectKey = $subject?->getKey();
        $subjectId = is_int($rawSubjectKey) || is_string($rawSubjectKey) ? $rawSubjectKey : null;
        $ownerKeyForDrivers = $request !== null ? ContextSigner::resolveOwnerKey($request) : null;
        $tokenOwnerKey = $ownerKeyForDrivers ?? 'guest:default';
        $activeDraftId ??= $form->getDraftId();

        $authContext = [
            'user' => $request?->user(),
            'record' => $subject,
            'form' => $form,
            'request' => $request,
        ];

        $nodes = $form->schema();

        // Draft list + optional active draft hydration.
        $availableDrafts = [];
        $resolvedDraftOverride = $draftOverrideValues;
        if ($config->draftsEnabled() && $ownerKeyForDrivers !== null) {
            $draftData = $this->loadDraftState(
                form: $form,
                config: $config,
                ownerKey: $ownerKeyForDrivers,
                subjectId: $subjectId,
                activeDraftId: $activeDraftId,
                hasExplicitOverride: $draftOverrideValues !== null,
            );
            $availableDrafts = $draftData['availableDrafts'];
            if ($resolvedDraftOverride === null && $draftData['overrideValues'] !== null) {
                $resolvedDraftOverride = $draftData['overrideValues'];
            }
        }

        // Initial values priority: explicit draft/restored override -> bound model -> defaults -> beforeFill/afterFill.
        $defaults = $this->extractDefaults($form, $authContext);
        $modelData = $subject !== null
            ? $this->hydrateRecordState($form, $subject, $authContext)
            : [];
        $modelData = $form->beforeFill($modelData);

        $initialValues = $this->mergeArraysRecursive($defaults, $modelData);
        if ($resolvedDraftOverride !== null) {
            $initialValues = $this->mergeArraysRecursive($initialValues, $resolvedDraftOverride);
        }

        $initialValues = $form->afterFill($initialValues);

        // Strip unauthorized keys from initialValues and collect serialized nodes + allowlists.
        /** @var array<string, class-string<OptionProviderContract>> $allowedProviders */
        $allowedProviders = [];
        /** @var list<string> $allowedUploads */
        $allowedUploads = [];
        /** @var array<string, mixed> $readOnlyValues */
        $readOnlyValues = [];
        /** @var array<string, string> $deprecatedFields */
        $deprecatedFields = [];
        /** @var list<string> $unauthorizedPaths */
        $unauthorizedPaths = [];

        $serializedSchema = $this->serializeNodes(
            nodes: $nodes,
            authContext: $authContext,
            config: $config,
            formId: $formId,
            routePrefix: $routePrefix,
            ownerKey: $tokenOwnerKey,
            subjectId: $subjectId,
            initialValues: $initialValues,
            modelData: $modelData,
            displayPrefix: null,
            trackingPrefix: null,
            repeaterPath: null,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            allowedProviders: $allowedProviders,
            allowedUploads: $allowedUploads,
            readOnlyValues: $readOnlyValues,
            deprecatedFields: $deprecatedFields,
            unauthorizedPaths: $unauthorizedPaths,
        );

        foreach ($unauthorizedPaths as $path) {
            PathResolver::forget($initialValues, $path);
            unset($readOnlyValues[$path]);
        }

        $this->stripUnauthorizedRepeaterChildValues($nodes, $authContext, $initialValues, null);

        // Server-side autosave pending restore.
        $pendingRestore = null;
        if ($config->autosaveEnabled() && $ownerKeyForDrivers !== null) {
            $pendingRestore = $this->loadPendingAutosave(
                form: $form,
                config: $config,
                ownerKey: $ownerKeyForDrivers,
                subject: $subject,
                subjectId: $subjectId,
                unauthorizedPaths: $unauthorizedPaths,
                nodes: $nodes,
                authContext: $authContext,
            );
        }

        $actions = $form->actions()->toArray($authContext);
        if ($config->getActionPosition() !== null) {
            $actions['position'] = $config->getActionPosition()->value;
        }

        $now = Carbon::now()->getTimestamp();
        $ttlMinutes = $this->contextTtlMinutes();
        $optimisticLockHash = ($subject !== null && $subject->exists && $config->usesOptimisticLock())
            ? OptimisticLockGuard::computeHash($subject, $config->getOptimisticLockColumn())
            : null;

        $contextToken = ContextSigner::issue(new ContextTokenPayload(
            v: 1,
            purpose: 'form',
            formClass: $form::class,
            formId: $formId,
            version: $form->version(),
            subjectType: $subjectType,
            subjectId: $subjectId,
            tenantId: null,
            ownerKey: $tokenOwnerKey,
            idempotencyKey: (string) Str::uuid(),
            optimisticLockHash: $optimisticLockHash,
            allowedProviders: $allowedProviders,
            allowedUploads: array_values(array_unique($allowedUploads)),
            issuedAt: $now,
            expiresAt: $now + ($ttlMinutes * 60),
            meta: [],
        ));

        return [
            'id' => $formId,
            'version' => $form->version(),
            'contextToken' => $contextToken,
            'errorBag' => $form->errorBag(),
            'mode' => $config->getMode()->value,
            'endpoint' => [
                'url' => $config->getEndpointUrl(),
                'method' => $config->getEndpointMethod(),
            ],
            'ui' => [
                'theme' => $config->getTheme()->value,
                'density' => $config->getDensity()->value,
                'columns' => $config->getColumns(),
                'gap' => $config->getGap(),
                'labelPosition' => $config->getLabelPosition()->value,
                'showProgress' => $config->showsProgress(),
                'dirtyGuard' => $config->hasDirtyGuard(),
                'clearWhenHidden' => $config->getClearWhenHidden()->value,
                'timezone' => $config->getTimezone(),
                'wizardNavigation' => $config->getWizardNavigation()->value,
                'errorDisplay' => $config->getErrorDisplay(),
                'modal' => $config->getModal(),
            ],
            'validation' => [
                'mode' => $config->getValidationMode()->value,
                'usePrecognition' => $config->usesPrecognition(),
                'endpoint' => $config->getValidateEndpoint(),
                'debounceMs' => $config->getValidationDebounceMs(),
            ],
            'autosave' => [
                'enabled' => $config->autosaveEnabled(),
                'driver' => $config->getAutosaveDriver(),
                'debounceMs' => $config->getAutosaveDebounceMs(),
                'endpoint' => "/{$routePrefix}/{$formId}/autosave",
                'ttlHours' => $config->getAutosaveTtlHours(),
                'pendingRestore' => $pendingRestore,
            ],
            'drafts' => [
                'enabled' => $config->draftsEnabled(),
                'activeDraftId' => $activeDraftId,
                'endpoint' => "/{$routePrefix}/{$formId}/drafts",
                'availableDrafts' => $availableDrafts,
            ],
            'initialValues' => $initialValues,
            'readOnlyValues' => $readOnlyValues,
            'deprecatedFields' => $deprecatedFields,
            'schema' => $serializedSchema,
            'actions' => $actions,
        ];
    }

    /**
     * Extract default values from visible/authorized schema fields.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function extractDefaults(AbstractForm $form, array $context = []): array
    {
        $defaults = [];
        $this->collectDefaults($form->schema(), $context, null, $defaults);

        return $defaults;
    }

    /**
     * Hydrate initial field state from a bound Eloquent model.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function hydrateRecordState(AbstractForm $form, Model $record, array $context = []): array
    {
        $state = [];
        $this->collectModelValues($form->schema(), $record, $context, null, $state);

        return $state;
    }

    /**
     * @param list<NodeContract> $nodes
     * @param array<string, mixed> $authContext
     * @param array<string, mixed> $initialValues
     * @param array<string, mixed> $modelData
     * @param array<string, class-string<OptionProviderContract>> $allowedProviders
     * @param list<string> $allowedUploads
     * @param array<string, mixed> $readOnlyValues
     * @param array<string, string> $deprecatedFields
     * @param list<string> $unauthorizedPaths
     * @return list<array<string, mixed>>
     */
    private function serializeNodes(
        array $nodes,
        array $authContext,
        FormConfig $config,
        string $formId,
        string $routePrefix,
        string $ownerKey,
        int|string|null $subjectId,
        array &$initialValues,
        array $modelData,
        ?string $displayPrefix,
        ?string $trackingPrefix,
        ?string $repeaterPath,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        array &$allowedProviders,
        array &$allowedUploads,
        array &$readOnlyValues,
        array &$deprecatedFields,
        array &$unauthorizedPaths,
    ): array {
        $serialized = [];

        foreach ($nodes as $node) {
            $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($node, $authContext);

            if (! $canSee) {
                $this->recordUnauthorizedPaths($node, $trackingPrefix, $unauthorizedPaths);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $containerCanEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext);
                $isRepeater = $node instanceof Repeater;

                if ($isRepeater) {
                    $containerDisplayPath = $this->joinPath($displayPrefix, $node->getName());
                    $containerTrackingPath = $this->joinPath($trackingPrefix, $node->getName());

                    $children = $this->serializeNodes(
                        nodes: $node->getChildren(),
                        authContext: $authContext,
                        config: $config,
                        formId: $formId,
                        routePrefix: $routePrefix,
                        ownerKey: $ownerKey,
                        subjectId: $subjectId,
                        initialValues: $initialValues,
                        modelData: $modelData,
                        displayPrefix: null,
                        trackingPrefix: $containerTrackingPath,
                        repeaterPath: $containerTrackingPath,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: ! $containerCanEdit,
                        allowedProviders: $allowedProviders,
                        allowedUploads: $allowedUploads,
                        readOnlyValues: $readOnlyValues,
                        deprecatedFields: $deprecatedFields,
                        unauthorizedPaths: $unauthorizedPaths,
                    );

                    $containerContext = [
                        ...$authContext,
                        'path' => $containerDisplayPath,
                        'formId' => $formId,
                        'routePrefix' => $routePrefix,
                    ];

                    $serializedContainer = $node instanceof AbstractContainer
                        ? $node->toArray($containerContext, $children)
                        : $node->toArray($containerContext);

                    $serializedContainer['path'] = $containerDisplayPath;
                    if (! $containerCanEdit) {
                        $serializedContainer['readonly'] = true;
                    }

                    $serialized[] = $this->normalizeEmptyProps($serializedContainer);

                    continue;
                }

                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextDisplayPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($displayPrefix, $groupPrefix)
                    : $displayPrefix;
                $nextTrackingPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;

                $children = $this->serializeNodes(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    config: $config,
                    formId: $formId,
                    routePrefix: $routePrefix,
                    ownerKey: $ownerKey,
                    subjectId: $subjectId,
                    initialValues: $initialValues,
                    modelData: $modelData,
                    displayPrefix: $nextDisplayPrefix,
                    trackingPrefix: $nextTrackingPrefix,
                    repeaterPath: $repeaterPath,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: ! $containerCanEdit,
                    allowedProviders: $allowedProviders,
                    allowedUploads: $allowedUploads,
                    readOnlyValues: $readOnlyValues,
                    deprecatedFields: $deprecatedFields,
                    unauthorizedPaths: $unauthorizedPaths,
                );

                $containerContext = [
                    ...$authContext,
                    'formId' => $formId,
                    'routePrefix' => $routePrefix,
                ];

                $serializedContainer = $node instanceof AbstractContainer
                    ? $node->toArray($containerContext, $children)
                    : $node->toArray($containerContext);

                if ($groupPrefix !== null && $groupPrefix !== '' && $nextDisplayPrefix !== null) {
                    $serializedContainer['path'] = $nextDisplayPrefix;
                }

                if (! $containerCanEdit) {
                    $serializedContainer['readonly'] = true;
                }

                $serialized[] = $this->normalizeEmptyProps($serializedContainer);

                continue;
            }

            if ($node instanceof AbstractDisplayElement) {
                $displayPath = $this->joinPath($displayPrefix, $node->getName());
                $serializedDisplay = $node->toArray([
                    ...$authContext,
                    'path' => $displayPath,
                ]);

                $serialized[] = $this->normalizeEmptyProps($serializedDisplay);

                continue;
            }

            if ($node instanceof FieldContract) {
                $fieldCanEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext);
                $displayPath = $this->joinPath($displayPrefix, $node->getName());
                $trackingPath = $this->joinPath($trackingPrefix, $node->getName());

                $fieldContext = [
                    ...$authContext,
                    'path' => $displayPath,
                    'formId' => $formId,
                    'routePrefix' => $routePrefix,
                ];

                if ($node instanceof AbstractOptionField && $node->getOptionProvider() !== null) {
                    $provider = $node->getOptionProvider();
                    $providerClass = $provider instanceof OptionProviderContract ? $provider::class : $provider;

                    if ($fieldCanEdit) {
                        $allowedProviders[$trackingPath] = $providerClass;
                    }

                    $fieldContext['remoteEndpoint'] = "/{$routePrefix}/{$formId}/fields/{$trackingPath}/options";

                    $selectedValues = $repeaterPath !== null
                        ? $this->collectRepeaterFieldValues($initialValues, $repeaterPath, $displayPath)
                        : $this->normalizeOptionValues(PathResolver::get($initialValues, $trackingPath));

                    if ($selectedValues !== []) {
                        $providerInstance = $provider instanceof OptionProviderContract
                            ? $provider
                            : $this->resolveOptionProvider($provider);

                        $user = $authContext['user'] ?? null;
                        $optionContext = new OptionContext(
                            formId: $formId,
                            fieldPath: $trackingPath,
                            ownerKey: $ownerKey,
                            subjectId: $subjectId,
                            dependencies: $initialValues,
                            tenantId: null,
                            user: $user instanceof Authenticatable ? $user : null,
                            meta: [],
                        );

                        $fieldContext['hydratedSelected'] = $providerInstance->resolveSelected($selectedValues, $optionContext);
                    }
                }

                if ($node instanceof FileUpload) {
                    $fieldContext['uploadEndpoint'] = "/{$routePrefix}/{$formId}/uploads/temp";
                    if ($fieldCanEdit && ! in_array($trackingPath, $allowedUploads, true)) {
                        $allowedUploads[] = $trackingPath;
                    }
                }

                $serializedField = $node->toArray($fieldContext);
                $serializedField['path'] = $displayPath;

                if (! $fieldCanEdit) {
                    $serializedField['readonly'] = true;
                    if ($repeaterPath === null) {
                        if (PathResolver::exists($modelData, $trackingPath)) {
                            $authoritative = PathResolver::get($modelData, $trackingPath);
                            PathResolver::set($initialValues, $trackingPath, $authoritative);
                            $readOnlyValues[$trackingPath] = $authoritative;
                        } elseif (PathResolver::exists($initialValues, $trackingPath)) {
                            $readOnlyValues[$trackingPath] = PathResolver::get($initialValues, $trackingPath);
                        }
                    }
                }

                if (($serializedField['clearWhenHidden'] ?? null) === null) {
                    $serializedField['clearWhenHidden'] = $config->getClearWhenHidden()->value;
                }

                if ($node instanceof AbstractField && $node->getDeprecated() !== null) {
                    $deprecatedFields[$trackingPath] = $node->getDeprecated();
                }

                $serialized[] = $this->normalizeEmptyProps($serializedField);
            }
        }

        return $serialized;
    }

    /**
     * @param list<NodeContract> $nodes
     * @param array<string, mixed> $context
     * @param array<string, mixed> $defaults
     */
    private function collectDefaults(array $nodes, array $context, ?string $prefix, array &$defaults): void
    {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $context)) {
                continue;
            }

            if ($node instanceof Repeater) {
                $path = $this->joinPath($prefix, $node->getName());
                if (! PathResolver::exists($defaults, $path)) {
                    PathResolver::set($defaults, $path, []);
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectDefaults($node->getChildren(), $context, $nextPrefix, $defaults);

                continue;
            }

            if ($node instanceof AbstractField && $node->hasDefault()) {
                $path = $this->joinPath($prefix, $node->getName());
                $defaultValue = $node->getDefault();
                if ($defaultValue instanceof \Closure) {
                    $defaultValue = $defaultValue($context);
                }

                PathResolver::set($defaults, $path, $defaultValue);
            }
        }
    }

    /**
     * @param list<NodeContract> $nodes
     * @param array<string, mixed> $context
     * @param array<string, mixed> $state
     */
    private function collectModelValues(
        array $nodes,
        Model|array $source,
        array $context,
        ?string $prefix,
        array &$state,
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $context)) {
                continue;
            }

            if ($node instanceof Repeater) {
                $path = $this->joinPath($prefix, $node->getName());
                $rows = $this->readRepeaterRowsFromSource($source, $node);
                if ($rows === null) {
                    continue;
                }

                $hydratedRows = [];
                foreach ($rows as $row) {
                    $hydratedRow = [];
                    $this->collectModelValues($node->getChildren(), $row, $context, null, $hydratedRow);
                    $hydratedRows[] = $hydratedRow;
                }

                PathResolver::set($state, $path, $hydratedRows);

                continue;
            }

            if ($node instanceof Group) {
                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $nextSource = $source;
                $relationship = $node->getRelationship();
                if ($relationship !== null && $source instanceof Model) {
                    $related = $source->getRelationValue($relationship);
                    if ($related instanceof Model) {
                        $nextSource = $related;
                    } elseif (is_array($related)) {
                        $nextSource = $related;
                    } else {
                        continue;
                    }
                } elseif ($groupPrefix !== null && $groupPrefix !== '') {
                    $nested = $this->readAttribute($source, $groupPrefix);
                    if ($nested['exists'] && ($nested['value'] instanceof Model || is_array($nested['value']))) {
                        $nextSource = $nested['value'];
                    }
                }

                $this->collectModelValues($node->getChildren(), $nextSource, $context, $nextPrefix, $state);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $this->collectModelValues($node->getChildren(), $source, $context, $prefix, $state);

                continue;
            }

            if (! $node instanceof FieldContract || $node instanceof PasswordInput) {
                continue;
            }

            $path = $this->joinPath($prefix, $node->getName());

            if ($node instanceof DateRangePicker && $node->getMappedKeys() !== null) {
                $mapped = $node->getMappedKeys();
                $startAttr = $this->readAttribute($source, $mapped['start']);
                $endAttr = $this->readAttribute($source, $mapped['end']);

                if ($startAttr['exists'] || $endAttr['exists']) {
                    $startVal = $startAttr['value'];
                    $endVal = $endAttr['value'];
                    $value = ($startVal === null && $endVal === null)
                        ? null
                        : ['start' => $startVal, 'end' => $endVal];

                    $value = $this->applyFieldHydration($node, $value, $source);
                    PathResolver::set($state, $path, $value);
                }

                continue;
            }

            if ($node instanceof AbstractOptionField && $node->getRelationship() !== null && $source instanceof Model) {
                $related = $source->getRelationValue($node->getRelationship());
                if ($related instanceof Collection) {
                    $keys = $related
                        ->map(static fn (mixed $item): mixed => $item instanceof Model ? $item->getKey() : $item)
                        ->values()
                        ->all();
                    $value = $this->applyFieldHydration($node, $keys, $source);
                    PathResolver::set($state, $path, $value);
                } elseif ($related instanceof Model) {
                    $value = $this->applyFieldHydration($node, $related->getKey(), $source);
                    PathResolver::set($state, $path, $value);
                }

                continue;
            }

            $attribute = $this->readAttribute($source, $node->getName());
            if (! $attribute['exists']) {
                continue;
            }

            $value = $this->applyFieldHydration($node, $attribute['value'], $source);
            PathResolver::set($state, $path, $value);
        }
    }

    /**
     * @param Model|array<int|string, mixed> $source
     * @return array{exists: bool, value: mixed}
     */
    private function readAttribute(Model|array $source, string $key): array
    {
        if (is_array($source)) {
            if (! array_key_exists($key, $source)) {
                return ['exists' => false, 'value' => null];
            }

            return ['exists' => true, 'value' => $source[$key]];
        }

        if (
            array_key_exists($key, $source->getAttributes())
            || $source->hasGetMutator($key)
            || $source->hasAttributeMutator($key)
            || $source->relationLoaded($key)
        ) {
            return ['exists' => true, 'value' => $source->getAttribute($key)];
        }

        return ['exists' => false, 'value' => null];
    }

    /**
     * @param Model|array<int|string, mixed> $source
     * @return list<Model|array<int|string, mixed>>|null
     */
    private function readRepeaterRowsFromSource(Model|array $source, Repeater $repeater): ?array
    {
        $relationship = $repeater->getRelationship();
        if ($relationship !== null && $source instanceof Model) {
            $related = $source->getRelationValue($relationship);
            if ($related instanceof Collection) {
                $rows = [];
                foreach ($related as $item) {
                    if ($item instanceof Model) {
                        $rowData = $item->attributesToArray();
                        $pivot = $item->getRelationValue('pivot');
                        if ($pivot instanceof Model) {
                            $rowData = [...$rowData, ...$pivot->attributesToArray()];
                        }
                        $rows[] = $rowData;
                    } elseif (is_array($item)) {
                        $rows[] = $item;
                    }
                }

                return $rows;
            }
        }

        $attribute = $this->readAttribute($source, $repeater->getName());
        if (! $attribute['exists'] || ! is_array($attribute['value'])) {
            return null;
        }

        $rows = [];
        foreach ($attribute['value'] as $item) {
            if ($item instanceof Model || is_array($item)) {
                $rows[] = $item;
            }
        }

        return $rows;
    }

    /**
     * @param Model|array<int|string, mixed> $source
     */
    private function applyFieldHydration(FieldContract $field, mixed $value, Model|array $source): mixed
    {
        $cast = $field->getCast();
        if ($cast !== null) {
            $value = $cast->toFrontend($value);
        }

        if ($field instanceof AbstractField) {
            $callback = $field->getHydrateCallback();
            if ($callback !== null) {
                $value = $callback($value, $source);
            }
        }

        return $value;
    }

    /**
     * @param list<string> $unauthorizedPaths
     */
    private function recordUnauthorizedPaths(NodeContract $node, ?string $trackingPrefix, array &$unauthorizedPaths): void
    {
        if ($node instanceof Repeater) {
            $unauthorizedPaths[] = $this->joinPath($trackingPrefix, $node->getName());

            return;
        }

        if ($node instanceof Group) {
            $nextPrefix = $node->getPrefix() !== null && $node->getPrefix() !== ''
                ? $this->joinPath($trackingPrefix, $node->getPrefix())
                : $trackingPrefix;

            foreach ($node->getChildren() as $child) {
                $this->recordUnauthorizedPaths($child, $nextPrefix, $unauthorizedPaths);
            }

            return;
        }

        if ($node instanceof ContainerContract) {
            foreach ($node->getChildren() as $child) {
                $this->recordUnauthorizedPaths($child, $trackingPrefix, $unauthorizedPaths);
            }

            return;
        }

        if ($node instanceof FieldContract) {
            $unauthorizedPaths[] = $this->joinPath($trackingPrefix, $node->getName());
        }
    }

    /**
     * @param list<NodeContract> $nodes
     * @param array<string, mixed> $authContext
     * @param array<string, mixed> $data
     */
    private function stripUnauthorizedRepeaterChildValues(
        array $nodes,
        array $authContext,
        array &$data,
        ?string $prefix,
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($data, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $childUnauthorized = [];
                foreach ($node->getChildren() as $child) {
                    if (! $this->nodeCanBeSeen($child, $authContext)) {
                        $this->recordUnauthorizedPaths($child, null, $childUnauthorized);
                    }
                }

                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $row */
                    foreach ($childUnauthorized as $childPath) {
                        PathResolver::forget($row, $childPath);
                    }

                    $this->stripUnauthorizedRepeaterChildValues($node->getChildren(), $authContext, $row, null);
                    $rows[$index] = $row;
                }

                PathResolver::set($data, $containerPath, $rows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->stripUnauthorizedRepeaterChildValues($node->getChildren(), $authContext, $data, $nextPrefix);
            }
        }
    }

    /**
     * @return array{availableDrafts: list<array<string, mixed>>, overrideValues: array<string, mixed>|null}
     */
    private function loadDraftState(
        AbstractForm $form,
        FormConfig $config,
        string $ownerKey,
        int|string|null $subjectId,
        ?string $activeDraftId,
        bool $hasExplicitOverride,
    ): array {
        if (! class_exists(DraftManager::class) || ! $this->container->bound(DraftManager::class)) {
            return ['availableDrafts' => [], 'overrideValues' => null];
        }

        $manager = $this->container->make(DraftManager::class);
        if (! $manager instanceof DraftManager) {
            return ['availableDrafts' => [], 'overrideValues' => null];
        }

        $driver = $manager->driver($config->getDraftDriver());
        $draftKey = new DraftKey(
            formKey: $form->id(),
            ownerKey: $ownerKey,
            subjectId: $subjectId,
            tenantId: null,
        );

        $availableDrafts = [];
        foreach ($driver->list($draftKey) as $record) {
            if (! $record instanceof DraftRecord) {
                continue;
            }

            $availableDrafts[] = [
                'id' => $record->id,
                'label' => $record->label,
                'version' => $record->version,
                'lastActiveStep' => $record->lastActiveStep,
                'updatedAt' => $this->formatTimestamp($record->updatedAt),
            ];
        }

        $overrideValues = null;
        if ($activeDraftId !== null && ! $hasExplicitOverride) {
            $activeDraft = $driver->find($draftKey, $activeDraftId);
            if ($activeDraft !== null) {
                $overrideValues = $form->hydrateDraftPayload($activeDraft->payload, $activeDraft->version);
            }
        }

        return [
            'availableDrafts' => $availableDrafts,
            'overrideValues' => $overrideValues,
        ];
    }

    /**
     * @param list<string> $unauthorizedPaths
     * @param list<NodeContract> $nodes
     * @param array<string, mixed> $authContext
     * @return array{savedAt: string|null, lastActiveStep: string|null, version: int, values: array<string, mixed>}|null
     */
    private function loadPendingAutosave(
        AbstractForm $form,
        FormConfig $config,
        string $ownerKey,
        ?Model $subject,
        int|string|null $subjectId,
        array $unauthorizedPaths,
        array $nodes,
        array $authContext,
    ): ?array {
        if (in_array($config->getAutosaveDriver(), self::CLIENT_ONLY_AUTOSAVE_DRIVERS, true)) {
            return null;
        }

        if (! class_exists(AutosaveManager::class) || ! $this->container->bound(AutosaveManager::class)) {
            return null;
        }

        $manager = $this->container->make(AutosaveManager::class);
        if (! $manager instanceof AutosaveManager) {
            return null;
        }

        $driver = $manager->driver($config->getAutosaveDriver());
        $autosaveKey = new AutosaveKey(
            formKey: $form->id(),
            ownerKey: $ownerKey,
            subjectId: $subjectId,
            tenantId: null,
        );

        $record = $driver->find($autosaveKey);
        if ($record === null) {
            return null;
        }

        if (! $this->isAutosaveNewerThanModel($record->savedAt, $subject)) {
            return null;
        }

        $values = $form->hydrateDraftPayload($record->payload, $record->version);
        foreach ($unauthorizedPaths as $path) {
            PathResolver::forget($values, $path);
        }
        $this->stripUnauthorizedRepeaterChildValues($nodes, $authContext, $values, null);

        return [
            'savedAt' => $this->formatTimestamp($record->savedAt),
            'lastActiveStep' => $record->lastActiveStep,
            'version' => $record->version,
            'values' => $values,
        ];
    }

    private function isAutosaveNewerThanModel(DateTimeInterface|string|null $savedAt, ?Model $subject): bool
    {
        if ($subject === null) {
            return true;
        }

        $modelUpdatedAt = $subject->getAttribute('updated_at');
        if (! $modelUpdatedAt instanceof DateTimeInterface && ! is_string($modelUpdatedAt)) {
            return true;
        }

        if ($savedAt === null) {
            return false;
        }

        try {
            $savedCarbon = $savedAt instanceof DateTimeInterface
                ? CarbonImmutable::instance($savedAt)
                : CarbonImmutable::parse($savedAt);
            $modelCarbon = $modelUpdatedAt instanceof DateTimeInterface
                ? CarbonImmutable::instance($modelUpdatedAt)
                : CarbonImmutable::parse($modelUpdatedAt);

            return $savedCarbon->greaterThan($modelCarbon);
        } catch (\Throwable) {
            return false;
        }
    }

    private function formatTimestamp(DateTimeInterface|string|null $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string, mixed> $initialValues
     * @return list<int|string>
     */
    private function collectRepeaterFieldValues(array $initialValues, ?string $repeaterPath, string $fieldName): array
    {
        if ($repeaterPath === null || $repeaterPath === '') {
            return [];
        }

        $rows = PathResolver::get($initialValues, $repeaterPath);
        if (! is_array($rows)) {
            return [];
        }

        $values = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            foreach ($this->normalizeOptionValues(PathResolver::get($row, $fieldName)) as $val) {
                if (! in_array($val, $values, true)) {
                    $values[] = $val;
                }
            }
        }

        return $values;
    }

    /**
     * @return list<int|string>
     */
    private function normalizeOptionValues(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        if (is_int($raw) || is_string($raw)) {
            return [$raw];
        }

        if (! is_array($raw)) {
            return [];
        }

        $values = [];
        foreach ($raw as $item) {
            if ((is_int($item) || is_string($item)) && $item !== '') {
                $values[] = $item;
            }
        }

        return $values;
    }

    /**
     * @param class-string<OptionProviderContract> $providerClass
     */
    private function resolveOptionProvider(string $providerClass): OptionProviderContract
    {
        $instance = $this->container->make($providerClass);
        if (! $instance instanceof OptionProviderContract) {
            throw new \InvalidArgumentException("Option provider [{$providerClass}] must implement " . OptionProviderContract::class . '.');
        }

        return $instance;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function normalizeEmptyProps(array $node): array
    {
        if (array_key_exists('props', $node) && is_array($node['props']) && $node['props'] === []) {
            $node['props'] = new stdClass();
        }

        return $node;
    }

    /**
     * Deep-merge associative arrays while replacing indexed lists.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $overlay
     * @return array<string, mixed>
     */
    public function mergeArraysRecursive(array $base, array $overlay): array
    {
        foreach ($overlay as $key => $value) {
            if (
                is_array($value)
                && isset($base[$key])
                && is_array($base[$key])
                && ! array_is_list($value)
                && ! array_is_list($base[$key])
            ) {
                /** @var array<string, mixed> $baseChild */
                $baseChild = $base[$key];
                /** @var array<string, mixed> $overlayChild */
                $overlayChild = $value;
                $base[$key] = $this->mergeArraysRecursive($baseChild, $overlayChild);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function nodeCanBeSeen(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeSeen')) {
            return $node->canBeSeen($context) !== false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function nodeCanBeEdited(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeEdited')) {
            return $node->canBeEdited($context) !== false;
        }

        return true;
    }

    private function joinPath(?string $prefix, string $segment): string
    {
        if ($prefix === null || $prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return "{$prefix}.{$segment}";
    }

    private function contextTtlMinutes(): int
    {
        if (! $this->container->bound('config')) {
            return 240;
        }

        $config = $this->container->make('config');
        if (! $config instanceof ConfigRepository) {
            return 240;
        }

        $ttl = $config->get('form-builder.security.context_ttl_minutes', 240);

        return is_int($ttl) && $ttl > 0 ? $ttl : (is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 240);
    }
}
