<?php

declare(strict_types=1);

namespace Eidos\Forms;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Caching\CompiledSchemaBlueprint;
use Eidos\Forms\Caching\SchemaCache;
use Eidos\Forms\Contracts\BlockContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\LookupProviderContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Eidos\Forms\Drivers\Schema\PhpSchemaDriver;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\DateTimePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Persistence\OptimisticLockGuard;
use Eidos\Forms\Security\InertiaHistoryEncryptor;
use Eidos\Forms\Security\SpamGuard;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\DevToolsGate;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\SchemaDefinitionResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use stdClass;

final class SchemaSerializer
{
    private const CLIENT_ONLY_AUTOSAVE_DRIVERS = ['local_storage', 'session_storage', 'indexed_db', 'null'];

    private readonly Container $container;

    private readonly ?FormulaParser $formulaParser;

    public function __construct(?Container $container = null, ?FormulaParser $formulaParser = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->formulaParser = $formulaParser;
    }

    /**
     * Serialize an AbstractForm into the canonical Phase 1 camelCase JSON schema.
     *
     * @param  array<string, mixed>|null  $draftOverrideValues
     * @return array<string, mixed>
     */
    public function serialize(
        AbstractForm $form,
        ?Request $request = null,
        ?string $activeDraftId = null,
        ?array $draftOverrideValues = null,
        bool $encryptHistory = true,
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
        $tenantId = $this->resolveTenantContext()->resolve($request);
        $activeDraftId ??= $form->getDraftId();

        $authContext = [
            'user' => $request?->user(),
            'record' => $subject,
            'form' => $form,
            'request' => $request,
        ];

        [$rawNodes, $driverVersion, $driverFingerprint] = $this->resolveSchemaSource($form, $config, $tenantId);
        $blueprint = $this->resolveCompiledBlueprint($form, $config, $rawNodes, $driverVersion, $driverFingerprint);
        $computedVariables = $blueprint !== null
            ? $blueprint->computedVariables
            : $this->serializeComputedVariables($config);
        $compiledFormulaAsts = $blueprint !== null ? $blueprint->formulaAsts : null;

        $featureGate = $this->container->bound(FeatureFlagGate::class)
            ? $this->container->make(FeatureFlagGate::class)
            : null;
        $featureScope = $request?->user() ?? $tenantId;
        $featurePrunedPaths = [];
        $nodes = $featureGate !== null
            ? $this->pruneFeatureGatedNodes($rawNodes, $featureGate, $featureScope, null, $featurePrunedPaths)
            : $rawNodes;

        // Draft list + optional active draft hydration.
        $availableDrafts = [];
        $resolvedDraftOverride = $draftOverrideValues;
        if ($config->draftsEnabled() && $ownerKeyForDrivers !== null) {
            $draftData = $this->loadDraftState(
                form: $form,
                config: $config,
                ownerKey: $ownerKeyForDrivers,
                subjectId: $subjectId,
                tenantId: $tenantId,
                activeDraftId: $activeDraftId,
                hasExplicitOverride: $draftOverrideValues !== null,
            );
            $availableDrafts = $draftData['availableDrafts'];
            if ($resolvedDraftOverride === null && $draftData['overrideValues'] !== null) {
                $resolvedDraftOverride = $draftData['overrideValues'];
            }
        }

        // Initial values priority: explicit draft/restored override -> bound model (or clone source) -> defaults -> beforeFill/afterFill.
        $defaults = $this->extractDefaults($form, $authContext);
        $cloneSource = $subject === null ? $form->getCloneSource() : null;
        $modelData = $subject !== null
            ? $this->hydrateRecordState($form, $subject, $authContext)
            : ($cloneSource !== null
                ? $this->hydrateCloneState(
                    form: $form,
                    source: $cloneSource['record'],
                    context: $authContext,
                    except: $cloneSource['except'],
                    includeSensitive: $cloneSource['includeSensitive'],
                )
                : []);
        $modelData = $form->beforeFill($modelData);

        $initialValues = $this->mergeArraysRecursive($defaults, $modelData);
        if ($resolvedDraftOverride !== null) {
            $initialValues = $this->mergeArraysRecursive($initialValues, $resolvedDraftOverride);
        }

        $initialValues = $form->afterFill($initialValues);

        // Strip unauthorized keys before serializeNodes() invokes OptionProvider::resolveSelected().
        $this->stripUnauthorizedValuesFromNodes($nodes, $authContext, $initialValues);

        // Collect serialized nodes + allowlists.
        /** @var array<string, class-string<OptionProviderContract>> $allowedProviders */
        $allowedProviders = [];
        /** @var list<string> $allowedUploads */
        $allowedUploads = [];
        /** @var array<string, array{provider: class-string<LookupProviderContract>, mapsTo: list<string>}> $allowedLookups */
        $allowedLookups = [];
        /** @var array<string, class-string<AbstractForm>> $allowedCreateForms */
        $allowedCreateForms = [];
        /** @var array<string, mixed> $readOnlyValues */
        $readOnlyValues = [];
        /** @var array<string, string> $deprecatedFields */
        $deprecatedFields = [];
        /** @var list<string> $unauthorizedPaths */
        $unauthorizedPaths = $featurePrunedPaths;

        /** @var array<string, bool> $fieldEditability */
        $fieldEditability = [];
        $this->collectFieldEditability(
            nodes: $nodes,
            authContext: $authContext,
            trackingPrefix: null,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            editability: $fieldEditability,
        );

        $now = Carbon::now()->getTimestamp();
        $ttlMinutes = $this->contextTtlMinutes();

        $serializedSchema = $this->serializeNodes(
            nodes: $nodes,
            authContext: $authContext,
            config: $config,
            formId: $formId,
            routePrefix: $routePrefix,
            ownerKey: $tokenOwnerKey,
            subjectId: $subjectId,
            tenantId: $tenantId,
            initialValues: $initialValues,
            modelData: $modelData,
            displayPrefix: null,
            trackingPrefix: null,
            uploadTrackingPrefix: null,
            unauthorizedPrefix: null,
            recordUnauthorized: true,
            repeaterPath: null,
            repeaterDataKey: null,
            repeaterTypeKey: null,
            repeaterBlockType: null,
            repeaterFramePrefixes: [],
            inBlockBuilder: false,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            allowedProviders: $allowedProviders,
            allowedUploads: $allowedUploads,
            allowedLookups: $allowedLookups,
            allowedCreateForms: $allowedCreateForms,
            fieldEditability: $fieldEditability,
            readOnlyValues: $readOnlyValues,
            deprecatedFields: $deprecatedFields,
            unauthorizedPaths: $unauthorizedPaths,
            issuedAt: $now,
            ttlMinutes: $ttlMinutes,
            compiledFormulaAsts: $compiledFormulaAsts,
        );

        $serializedSchema = $this->pruneStepJumpTargets($serializedSchema);

        if ($unauthorizedPaths !== []) {
            /** @var array<string, mixed> $cleanedInitialValues */
            $cleanedInitialValues = PathResolver::forgetAtPaths($initialValues, $unauthorizedPaths);
            $initialValues = $cleanedInitialValues;
            foreach ($unauthorizedPaths as $path) {
                unset($readOnlyValues[$path]);
            }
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
                tenantId: $tenantId,
                nodes: $nodes,
                authContext: $authContext,
            );
        }

        $actionArea = $form->actions();
        if ($featureGate !== null) {
            $allowedActions = [];
            foreach ($actionArea->getActions() as $action) {
                if ($featureGate->allows($action->getFeatureFlag(), $action->isFeatureFlagNegated(), $featureScope)) {
                    $allowedActions[] = $action;
                }
            }
            $actionArea = (clone $actionArea)->actions($allowedActions);
        }

        $actions = $actionArea->toArray($authContext);
        if ($config->getActionPosition() !== null) {
            $actions['position'] = $config->getActionPosition()->value;
        }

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
            tenantId: $tenantId,
            ownerKey: $tokenOwnerKey,
            idempotencyKey: (string) Str::uuid(),
            optimisticLockHash: $optimisticLockHash,
            allowedProviders: $allowedProviders,
            allowedUploads: array_values(array_unique($allowedUploads)),
            issuedAt: $now,
            expiresAt: $now + ($ttlMinutes * 60),
            meta: [],
            allowedLookups: $allowedLookups,
            allowedCreateForms: $allowedCreateForms,
        ));

        $payload = [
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
                'shortcuts' => $config->getShortcuts(),
                'layout' => $config->getLayout()->value,
                'splitPreview' => $config->getSplitPreview(),
                'outlineSidebar' => $config->getOutlineSidebar(),
                'filter' => $config->getFilter(),
                'bulkEdit' => $config->getBulkEdit(),
                'conversational' => $config->getConversational(),
                'history' => $config->getHistoryConfig(),
            ],
            'validation' => [
                'mode' => $config->getValidationMode()->value,
                'usePrecognition' => $config->usesPrecognition(),
                'endpoint' => $config->getValidateEndpoint(),
                'debounceMs' => $config->getValidationDebounceMs(),
                'softMode' => $config->getSoftValidationMode()->value,
            ],
            'autosave' => [
                'enabled' => $config->autosaveEnabled(),
                'driver' => $config->getAutosaveDriver(),
                'debounceMs' => $config->getAutosaveDebounceMs(),
                'endpoint' => "/{$routePrefix}/{$formId}/autosave",
                'ttlHours' => $config->getAutosaveTtlHours(),
                'storageScope' => TenantContext::browserStorageScope($tenantId),
                'subjectKey' => $subjectId !== null ? (string) $subjectId : null,
                'offlineQueue' => $config->hasOfflineQueue(),
                'crossTabSync' => $config->hasCrossTabSync(),
                'pendingRestore' => $pendingRestore,
            ],
            'drafts' => [
                'enabled' => $config->draftsEnabled(),
                'activeDraftId' => $activeDraftId,
                'endpoint' => "/{$routePrefix}/{$formId}/drafts",
                'availableDrafts' => $availableDrafts,
            ],
            'templates' => [
                'enabled' => $config->templatesEnabled(),
                'allowShared' => $config->templatesAllowShared(),
                'endpoint' => $config->templatesEnabled() ? "/{$routePrefix}/{$formId}/templates" : null,
            ],
            'revisions' => [
                'enabled' => $config->revisionsEnabled(),
                'endpoint' => $config->revisionsEnabled() ? "/{$routePrefix}/{$formId}/revisions" : null,
            ],
            'initialValues' => $initialValues === [] ? new stdClass : $initialValues,
            'readOnlyValues' => $readOnlyValues === [] ? new stdClass : $readOnlyValues,
            'deprecatedFields' => $deprecatedFields === [] ? new stdClass : $deprecatedFields,
            'computedVariables' => $computedVariables,
            'schema' => $serializedSchema,
            'actions' => $actions,
        ];

        if (DevToolsGate::isInspectorEnabled($this->container)) {
            $payload['dev'] = [
                'inspectorEnabled' => true,
                'redactedPaths' => $form->getRedactedPaths(),
                'fakeDataEndpoint' => "/{$routePrefix}/{$formId}/dev/fake-data",
            ];
        }

        $spamPayload = $this->serializeSpamConfig($formId, $config);
        if ($spamPayload !== null) {
            $payload['spam'] = $spamPayload;
        }

        if ($this->isTelemetryEnabledForForm($config)) {
            $payload['telemetry'] = [
                'enabled' => true,
                'endpoint' => "/{$routePrefix}/{$formId}/telemetry",
            ];
        }

        if ($config->isPdfExportEnabled()) {
            $payload['pdf'] = [
                'enabled' => true,
                'endpoint' => "/{$routePrefix}/{$formId}/pdf",
            ];
        }

        if ($encryptHistory && $request !== null && $this->container->bound(InertiaHistoryEncryptor::class)) {
            $this->container->make(InertiaHistoryEncryptor::class)->encryptForNodes($nodes, $request, $authContext);
        }

        return $payload;
    }

    /**
     * Strip unauthorized (`canSee(false)`) fields and nested repeater child values in place.
     *
     * @param  array<string, mixed>  $values
     */
    public function stripUnauthorizedValues(AbstractForm $form, array &$values, ?Request $request = null): void
    {
        $authContext = [
            'user' => $request?->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $this->stripUnauthorizedValuesFromNodes($form->resolvedSchema(), $authContext, $values);
    }

    /**
     * Collect unauthorized (`canSee(false)`) exact and wildcard dot paths for pruning flat diff maps.
     *
     * @return list<string>
     */
    public function getUnauthorizedPaths(AbstractForm $form, ?Request $request = null): array
    {
        $authContext = [
            'user' => $request?->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $paths = [];
        $this->collectUnauthorizedPathPatterns($form->resolvedSchema(), $authContext, null, $paths);

        return array_values(array_unique($paths));
    }

    /**
     * Collect paths of visible nodes that are (or contain) a BlockBuilder,
     * so callers can filter `old`/`new` change arrays per block type without
     * losing or cross-contaminating fields across sibling block types.
     *
     * @return list<string>
     */
    public function getBlockBuilderPaths(AbstractForm $form, ?Request $request = null): array
    {
        $authContext = [
            'user' => $request?->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $paths = [];
        $this->collectBlockBuilderPaths($form->resolvedSchema(), $authContext, null, $paths);

        return array_values(array_unique($paths));
    }

    /**
     * Strip unauthorized fields and disallowed BlockBuilder entries from a single
     * change value (`old` or `new`) at `$path`.
     */
    public function stripUnauthorizedValueAtPath(
        AbstractForm $form,
        string $path,
        mixed $value,
        ?Request $request = null,
    ): mixed {
        if (! is_array($value)) {
            return $value;
        }

        $wrapper = [];
        PathResolver::set($wrapper, $path, $value);
        $this->stripUnauthorizedValues($form, $wrapper, $request);

        return PathResolver::get($wrapper, $path, []);
    }

    /**
     * Hydrate initial create-mode values by cloning a source Eloquent model without binding it to the form.
     *
     * @param  array<string, mixed>  $context
     * @param  list<string>  $except
     * @return array<string, mixed>
     */
    public function hydrateCloneState(
        AbstractForm $form,
        Model $source,
        array $context = [],
        array $except = [],
        bool $includeSensitive = false,
    ): array {
        $state = $this->hydrateRecordState($form, $source, $context);

        if ($except !== []) {
            /** @var array<string, mixed> $state */
            $state = PathResolver::forgetAtPaths($state, $except);
        }

        if (! $includeSensitive) {
            $redactedPaths = $form->getRedactedPaths();
            if ($redactedPaths !== []) {
                /** @var array<string, mixed> $state */
                $state = PathResolver::forgetAtPaths($state, $redactedPaths);
            }
        }

        $this->stripRepeaterPrimaryKeys($form->resolvedSchema(), $source, $state, null);

        return $state;
    }

    /**
     * Extract default values from visible/authorized schema fields.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function extractDefaults(AbstractForm $form, array $context = []): array
    {
        $defaults = [];
        $this->collectDefaults($form->resolvedSchema(), $context, null, $defaults);

        return $defaults;
    }

    /**
     * Hydrate initial field state from a bound Eloquent model.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function hydrateRecordState(AbstractForm $form, Model $record, array $context = []): array
    {
        $state = [];
        $this->collectModelValues($form->resolvedSchema(), $record, $context, null, $state);

        return $state;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $initialValues
     * @param  array<string, mixed>  $modelData
     * @param  list<string>  $repeaterFramePrefixes
     * @param  array<string, class-string<OptionProviderContract>>  $allowedProviders
     * @param  list<string>  $allowedUploads
     * @param  array<string, array{provider: class-string<LookupProviderContract>, mapsTo: list<string>}>  $allowedLookups
     * @param  array<string, class-string<AbstractForm>>  $allowedCreateForms
     * @param  array<string, bool>  $fieldEditability
     * @param  array<string, mixed>  $readOnlyValues
     * @param  array<string, string>  $deprecatedFields
     * @param  list<string>  $unauthorizedPaths
     * @param  array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>|null  $compiledFormulaAsts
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
        int|string|null $tenantId,
        array &$initialValues,
        array $modelData,
        ?string $displayPrefix,
        ?string $trackingPrefix,
        ?string $uploadTrackingPrefix,
        ?string $unauthorizedPrefix,
        bool $recordUnauthorized,
        ?string $repeaterPath,
        ?string $repeaterDataKey,
        ?string $repeaterTypeKey,
        ?string $repeaterBlockType,
        array $repeaterFramePrefixes,
        bool $inBlockBuilder,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        array &$allowedProviders,
        array &$allowedUploads,
        array &$allowedLookups,
        array &$allowedCreateForms,
        array $fieldEditability,
        array &$readOnlyValues,
        array &$deprecatedFields,
        array &$unauthorizedPaths,
        int $issuedAt,
        int $ttlMinutes,
        ?array $compiledFormulaAsts = null,
    ): array {
        $serialized = [];

        foreach ($nodes as $node) {
            $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($node, $authContext);

            if (! $canSee) {
                if ($recordUnauthorized) {
                    $this->recordUnauthorizedPaths($node, $unauthorizedPrefix, $unauthorizedPaths);
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $containerCanEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext);

                if ($node instanceof BlockBuilder) {
                    $containerDisplayPath = $this->joinPath($displayPrefix, $node->getName());
                    $containerTrackingPath = $this->joinPath($trackingPrefix, $node->getName());
                    $containerUploadTrackingPath = $this->joinPath($uploadTrackingPrefix, $node->getName());
                    $typeKey = $node->getTypeKey();
                    $dataKey = $node->getDataKey();

                    $allowedBlocks = [];
                    foreach ($node->getBlocks() as $block) {
                        if ($block->canBeSeen($authContext)) {
                            $allowedBlocks[$block->getType()] = $block;
                        }
                    }

                    $existingItems = PathResolver::get($initialValues, $containerTrackingPath);
                    if (is_array($existingItems)) {
                        $filteredItems = [];
                        foreach ($existingItems as $item) {
                            if (! is_array($item)) {
                                continue;
                            }

                            $itemType = $item[$typeKey] ?? null;
                            if (! is_string($itemType) || ! isset($allowedBlocks[$itemType])) {
                                continue;
                            }

                            $filteredItems[] = $item;
                        }

                        PathResolver::set($initialValues, $containerTrackingPath, $filteredItems);
                    }

                    $serializedBlocks = [];
                    foreach ($allowedBlocks as $blockType => $block) {
                        $blockTrackingPrefix = "{$containerTrackingPath}.{$blockType}.{$dataKey}";
                        $blockUploadPrefix = "{$containerUploadTrackingPath}.{$blockType}.{$dataKey}";
                        $blockChildren = $this->serializeNodes(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            config: $config,
                            formId: $formId,
                            routePrefix: $routePrefix,
                            ownerKey: $ownerKey,
                            subjectId: $subjectId,
                            tenantId: $tenantId,
                            initialValues: $initialValues,
                            modelData: $modelData,
                            displayPrefix: null,
                            trackingPrefix: $blockTrackingPrefix,
                            uploadTrackingPrefix: $blockUploadPrefix,
                            unauthorizedPrefix: null,
                            recordUnauthorized: false,
                            repeaterPath: $containerTrackingPath,
                            repeaterDataKey: $dataKey,
                            repeaterTypeKey: $typeKey,
                            repeaterBlockType: $blockType,
                            repeaterFramePrefixes: [...$repeaterFramePrefixes, $containerTrackingPath],
                            inBlockBuilder: true,
                            ancestorCannotSee: false,
                            ancestorCannotEdit: ! $containerCanEdit,
                            allowedProviders: $allowedProviders,
                            allowedUploads: $allowedUploads,
                            allowedLookups: $allowedLookups,
                            allowedCreateForms: $allowedCreateForms,
                            fieldEditability: $fieldEditability,
                            readOnlyValues: $readOnlyValues,
                            deprecatedFields: $deprecatedFields,
                            unauthorizedPaths: $unauthorizedPaths,
                            issuedAt: $issuedAt,
                            ttlMinutes: $ttlMinutes,
                            compiledFormulaAsts: $compiledFormulaAsts,
                        );

                        $serializedBlocks[] = [
                            'type' => $block->getType(),
                            'label' => $block->getLabel(),
                            'description' => $block->getDescription(),
                            'icon' => $block->getIcon(),
                            'maxInstances' => $block->getMaxInstances(),
                            'conditions' => [
                                'visible' => $block->getVisibleCondition()?->toArray(),
                            ],
                            'children' => $blockChildren,
                        ];
                    }

                    $containerContext = [
                        ...$authContext,
                        'path' => $containerDisplayPath,
                        'formId' => $formId,
                        'routePrefix' => $routePrefix,
                    ];

                    $serializedContainer = $node->toArray($containerContext, []);
                    $serializedContainer['path'] = $containerDisplayPath;
                    if (! isset($serializedContainer['props']) || ! is_array($serializedContainer['props'])) {
                        $serializedContainer['props'] = [];
                    }
                    $serializedContainer['props']['blocks'] = $serializedBlocks;
                    if (! $containerCanEdit) {
                        $serializedContainer['readonly'] = true;
                    }

                    $serialized[] = $this->normalizeEmptyProps($serializedContainer);

                    continue;
                }

                $isRepeater = $node instanceof Repeater;

                if ($isRepeater) {
                    $containerDisplayPath = $this->joinPath($displayPrefix, $node->getName());
                    $containerTrackingPath = $this->joinPath($trackingPrefix, $node->getName());
                    $containerUploadTrackingPath = $this->joinPath($uploadTrackingPrefix, $node->getName());
                    $containerUnauthorizedPrefix = $this->joinPath($unauthorizedPrefix, $node->getName()).'.*';

                    $children = $this->serializeNodes(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        authContext: $authContext,
                        config: $config,
                        formId: $formId,
                        routePrefix: $routePrefix,
                        ownerKey: $ownerKey,
                        subjectId: $subjectId,
                        tenantId: $tenantId,
                        initialValues: $initialValues,
                        modelData: $modelData,
                        displayPrefix: null,
                        trackingPrefix: $containerTrackingPath,
                        uploadTrackingPrefix: $containerUploadTrackingPath,
                        unauthorizedPrefix: $containerUnauthorizedPrefix,
                        recordUnauthorized: $recordUnauthorized,
                        repeaterPath: $containerTrackingPath,
                        repeaterDataKey: null,
                        repeaterTypeKey: null,
                        repeaterBlockType: null,
                        repeaterFramePrefixes: [...$repeaterFramePrefixes, $containerTrackingPath],
                        inBlockBuilder: $inBlockBuilder,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: ! $containerCanEdit,
                        allowedProviders: $allowedProviders,
                        allowedUploads: $allowedUploads,
                        allowedLookups: $allowedLookups,
                        allowedCreateForms: $allowedCreateForms,
                        fieldEditability: $fieldEditability,
                        readOnlyValues: $readOnlyValues,
                        deprecatedFields: $deprecatedFields,
                        unauthorizedPaths: $unauthorizedPaths,
                        issuedAt: $issuedAt,
                        ttlMinutes: $ttlMinutes,
                        compiledFormulaAsts: $compiledFormulaAsts,
                    );

                    $containerContext = [
                        ...$authContext,
                        'path' => $containerDisplayPath,
                        'formId' => $formId,
                        'routePrefix' => $routePrefix,
                    ];

                    $serializedContainer = $node->toArray($containerContext, $children);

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
                $nextUploadTrackingPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($uploadTrackingPrefix, $groupPrefix)
                    : $uploadTrackingPrefix;
                $nextUnauthorizedPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($unauthorizedPrefix, $groupPrefix)
                    : $unauthorizedPrefix;

                $children = $this->serializeNodes(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    config: $config,
                    formId: $formId,
                    routePrefix: $routePrefix,
                    ownerKey: $ownerKey,
                    subjectId: $subjectId,
                    tenantId: $tenantId,
                    initialValues: $initialValues,
                    modelData: $modelData,
                    displayPrefix: $nextDisplayPrefix,
                    trackingPrefix: $nextTrackingPrefix,
                    uploadTrackingPrefix: $nextUploadTrackingPrefix,
                    unauthorizedPrefix: $nextUnauthorizedPrefix,
                    recordUnauthorized: $recordUnauthorized,
                    repeaterPath: $repeaterPath,
                    repeaterDataKey: $repeaterDataKey,
                    repeaterTypeKey: $repeaterTypeKey,
                    repeaterBlockType: $repeaterBlockType,
                    repeaterFramePrefixes: $repeaterFramePrefixes,
                    inBlockBuilder: $inBlockBuilder,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: ! $containerCanEdit,
                    allowedProviders: $allowedProviders,
                    allowedUploads: $allowedUploads,
                    allowedLookups: $allowedLookups,
                    allowedCreateForms: $allowedCreateForms,
                    fieldEditability: $fieldEditability,
                    readOnlyValues: $readOnlyValues,
                    deprecatedFields: $deprecatedFields,
                    unauthorizedPaths: $unauthorizedPaths,
                    issuedAt: $issuedAt,
                    ttlMinutes: $ttlMinutes,
                    compiledFormulaAsts: $compiledFormulaAsts,
                );

                $containerContext = [
                    ...$authContext,
                    'formId' => $formId,
                    'routePrefix' => $routePrefix,
                ];

                $serializedContainer = $node instanceof AbstractContainer
                    ? $node->toArray($containerContext, $children)
                    : $node->toArray($containerContext);

                if ($groupPrefix !== null && $groupPrefix !== '') {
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
                        ? $this->collectRepeaterFieldValues(
                            initialValues: $initialValues,
                            repeaterPath: $repeaterPath,
                            fieldName: $displayPath,
                            repeaterDataKey: $repeaterDataKey,
                            repeaterTypeKey: $repeaterTypeKey,
                            repeaterBlockType: $repeaterBlockType,
                        )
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
                            tenantId: $tenantId,
                            user: $user instanceof Authenticatable ? $user : null,
                            meta: [],
                        );

                        $fieldContext['hydratedSelected'] = $providerInstance->resolveSelected($selectedValues, $optionContext);
                    }
                }

                $uploadTrackingPath = null;
                if ($node instanceof FileUpload) {
                    $uploadTrackingPath = $this->joinPath($uploadTrackingPrefix, $node->getName());
                    $fieldContext['uploadEndpoint'] = "/{$routePrefix}/{$formId}/uploads/temp";
                    if ($fieldCanEdit && ! in_array($uploadTrackingPath, $allowedUploads, true)) {
                        $allowedUploads[] = $uploadTrackingPath;
                    }
                }

                $serializedField = $node->toArray($fieldContext);
                $serializedField['path'] = $displayPath;

                if ($uploadTrackingPath !== null && $inBlockBuilder) {
                    if (! isset($serializedField['props']) || ! is_array($serializedField['props'])) {
                        $serializedField['props'] = [];
                    }

                    $serializedField['props']['uploadFieldPath'] = $uploadTrackingPath;
                }

                $serializedField['formula'] = $this->serializeFieldFormula($node, $trackingPath, $compiledFormulaAsts);
                if ($serializedField['formula'] !== null) {
                    $serializedField['readonly'] = true;
                }

                $serializedField['defaultFrom'] = $this->serializeFieldDefaultFrom($node, $trackingPath, $compiledFormulaAsts);

                $serializedField['lookup'] = $this->serializeFieldLookup(
                    node: $node,
                    fieldCanEdit: $fieldCanEdit,
                    trackingPath: $trackingPath,
                    formId: $formId,
                    routePrefix: $routePrefix,
                    repeaterFramePrefixes: $repeaterFramePrefixes,
                    fieldEditability: $fieldEditability,
                    allowedLookups: $allowedLookups,
                );

                $serializedField['createOptionForm'] = $this->serializeCreateOptionForm(
                    node: $node,
                    fieldCanEdit: $fieldCanEdit,
                    trackingPath: $trackingPath,
                    formId: $formId,
                    routePrefix: $routePrefix,
                    ownerKey: $ownerKey,
                    tenantId: $tenantId,
                    issuedAt: $issuedAt,
                    ttlMinutes: $ttlMinutes,
                    allowedCreateForms: $allowedCreateForms,
                );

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

                if ($node instanceof AbstractField) {
                    $softValidationMode = $node->getSoftValidationMode();
                    if ($softValidationMode !== null) {
                        $serializedField['softValidationMode'] = $softValidationMode->value;
                    }
                }

                $serialized[] = $this->normalizeEmptyProps($serializedField);
            }
        }

        return $serialized;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $defaults
     */
    private function collectDefaults(array $nodes, array $context, ?string $prefix, array &$defaults): void
    {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $context)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $path = $this->joinPath($prefix, $node->getName());
                if (! PathResolver::exists($defaults, $path)) {
                    PathResolver::set($defaults, $path, []);
                }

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
     * @param  list<NodeContract>  $nodes
     * @param  Model|array<int|string, mixed>  $source
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $state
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

            if ($node instanceof BlockBuilder) {
                $path = $this->joinPath($prefix, $node->getName());
                $attribute = $this->readAttribute($source, $node->getName());
                if (! $attribute['exists'] || ! is_array($attribute['value'])) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $hydratedItems = [];
                foreach ($attribute['value'] as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $blockType = $item[$typeKey] ?? null;
                    if (! is_string($blockType)) {
                        continue;
                    }

                    $block = $node->getBlock($blockType);
                    if ($block === null || ! $block->canBeSeen($context)) {
                        continue;
                    }

                    $rawData = $item[$dataKey] ?? [];
                    if (! is_array($rawData)) {
                        $rawData = [];
                    }

                    /** @var array<string, mixed> $rawData */
                    $hydratedData = [];
                    $this->collectModelValues($block->getSchema(), $rawData, $context, null, $hydratedData);

                    $hydratedItems[] = [
                        $typeKey => $blockType,
                        $dataKey => $hydratedData,
                    ];
                }

                PathResolver::set($state, $path, $hydratedItems);

                continue;
            }

            if ($node instanceof Repeater) {
                $path = $this->joinPath($prefix, $node->getName());
                $rows = $this->readRepeaterRowsFromSource($source, $node);
                if ($rows === null) {
                    continue;
                }

                $repeaterNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                $keyName = $this->resolveRepeaterKeyName($node, $source);
                $hydratedRows = [];
                foreach ($rows as $row) {
                    $hydratedRow = [];
                    $this->collectModelValues($repeaterNodes, $row, $context, null, $hydratedRow);

                    if ($keyName !== null && ! array_key_exists($keyName, $hydratedRow)) {
                        $rawKey = $row instanceof Model
                            ? ['exists' => true, 'value' => $row->getKey()]
                            : $this->readAttribute($row, $keyName);
                        if (
                            $rawKey['exists']
                            && (is_int($rawKey['value']) || is_string($rawKey['value']))
                            && $rawKey['value'] !== ''
                        ) {
                            $hydratedRow[$keyName] = $rawKey['value'];
                        }
                    }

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
                    if ($nested['exists']) {
                        if ($nested['value'] === null) {
                            continue;
                        }

                        if ($nested['value'] instanceof Model || is_array($nested['value'])) {
                            $nextSource = $nested['value'];
                        }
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
     * @param  Model|array<int|string, mixed>  $source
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
     * @param  Model|array<int|string, mixed>  $source
     * @return list<Model|array<int|string, mixed>>|null
     */
    private function readRepeaterRowsFromSource(Model|array $source, Repeater $repeater): ?array
    {
        $relationship = $repeater->getRelationship();
        if ($relationship !== null && $source instanceof Model) {
            $related = $source->getRelationValue($relationship);
            if ($related instanceof Collection) {
                $pivotFieldNames = $this->collectPivotFieldNames($repeater->getPivotSchema());
                $rows = [];
                foreach ($related as $item) {
                    if ($item instanceof Model) {
                        $rowData = $item->attributesToArray();
                        $itemKeyName = $item->getKeyName();
                        $itemKey = $item->getKey();
                        if ((is_int($itemKey) || is_string($itemKey)) && $itemKey !== '' && ! array_key_exists($itemKeyName, $rowData)) {
                            $rowData[$itemKeyName] = $itemKey;
                        }

                        $pivot = $item->getRelationValue('pivot');
                        if ($pivot instanceof Model) {
                            foreach ($pivot->attributesToArray() as $pivotKey => $pivotValue) {
                                if ($pivotKey === $itemKeyName) {
                                    continue;
                                }

                                if ($pivotFieldNames !== [] && isset($pivotFieldNames[$pivotKey])) {
                                    $rowData[$pivotKey] = $pivotValue;
                                } elseif ($pivotFieldNames === [] && ! array_key_exists($pivotKey, $rowData)) {
                                    $rowData[$pivotKey] = $pivotValue;
                                }
                            }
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
     * @param  Model|array<int|string, mixed>  $source
     */
    private function applyFieldHydration(FieldContract $field, mixed $value, Model|array $source): mixed
    {
        $cast = $field->getCast();
        if ($cast !== null) {
            $value = $cast->toFrontend($value);
        } elseif ($field instanceof DatePicker || $field instanceof DateTimePicker) {
            if ($value instanceof DateTimeInterface) {
                $value = $value->format($field->getFormat());
            }
        } elseif ($field instanceof DateRangePicker && is_array($value)) {
            $format = $field->getFormat();
            foreach (['start', 'end'] as $bound) {
                if (array_key_exists($bound, $value) && $value[$bound] instanceof DateTimeInterface) {
                    $value[$bound] = $value[$bound]->format($format);
                }
            }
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
     * @param  list<string>  $unauthorizedPaths
     */
    private function recordUnauthorizedPaths(NodeContract $node, ?string $trackingPrefix, array &$unauthorizedPaths): void
    {
        if ($node instanceof BlockBuilder) {
            $unauthorizedPaths[] = $this->joinPath($trackingPrefix, $node->getName());

            return;
        }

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
     * @param  list<NodeContract>  $nodes
     * @return array<string, true>
     */
    private function collectPivotFieldNames(array $nodes): array
    {
        $names = [];
        foreach ($nodes as $node) {
            if ($node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== '') {
                $names[$node->getPrefix()] = true;

                continue;
            }

            if ($node instanceof ContainerContract) {
                foreach ($this->collectPivotFieldNames($node->getChildren()) as $childName => $present) {
                    $names[$childName] = $present;
                }

                continue;
            }

            if ($node instanceof FieldContract && $node->getName() !== '') {
                $names[$node->getName()] = true;
            }
        }

        return $names;
    }

    /**
     * @param  Model|array<int|string, mixed>  $source
     */
    private function resolveRepeaterKeyName(Repeater $repeater, Model|array $source): ?string
    {
        $relationship = $repeater->getRelationship();
        if ($relationship === null) {
            return null;
        }

        if ($source instanceof Model && method_exists($source, $relationship)) {
            $relation = $source->{$relationship}();
            if ($relation instanceof Relation) {
                return $relation->getRelated()->getKeyName();
            }
        }

        return 'id';
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $data
     */
    private function stripUnauthorizedValuesFromNodes(array $nodes, array $authContext, array &$data): void
    {
        $unauthorizedPaths = [];
        $this->collectUnauthorizedNodePaths($nodes, $authContext, null, $unauthorizedPaths);

        if ($unauthorizedPaths !== []) {
            /** @var array<string, mixed> $cleaned */
            $cleaned = PathResolver::forgetAtPaths($data, $unauthorizedPaths);
            $data = $cleaned;
        }

        $this->stripUnauthorizedRepeaterChildValues($nodes, $authContext, $data, null);
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $paths
     */
    private function collectUnauthorizedPathPatterns(
        array $nodes,
        array $authContext,
        ?string $prefix,
        array &$paths,
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $authContext)) {
                $this->recordUnauthorizedPaths($node, $prefix, $paths);

                continue;
            }

            if ($node instanceof BlockBuilder) {
                $blockPrefix = $this->joinPath($prefix, $node->getName()).'.*.'.$node->getDataKey();
                foreach ($node->getBlocks() as $block) {
                    if ($block->canBeSeen($authContext)) {
                        $this->collectUnauthorizedPathPatterns($block->getSchema(), $authContext, $blockPrefix, $paths);
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPrefix = $this->joinPath($prefix, $node->getName()).'.*';
                $this->collectUnauthorizedPathPatterns([...$node->getChildren(), ...$node->getPivotSchema()], $authContext, $repeaterPrefix, $paths);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectUnauthorizedPathPatterns($node->getChildren(), $authContext, $nextPrefix, $paths);
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $paths
     */
    private function collectBlockBuilderPaths(
        array $nodes,
        array $authContext,
        ?string $prefix,
        array &$paths,
    ): bool {
        $containsBlockBuilder = false;

        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $paths[] = $this->joinPath($prefix, $node->getName());
                $containsBlockBuilder = true;

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $childNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                if ($this->collectBlockBuilderPaths($childNodes, $authContext, "{$containerPath}.*", $paths)) {
                    $paths[] = $containerPath;
                    $containsBlockBuilder = true;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                if ($this->collectBlockBuilderPaths($node->getChildren(), $authContext, $nextPrefix, $paths)) {
                    if ($nextPrefix !== null && $nextPrefix !== '' && $groupPrefix !== null && $groupPrefix !== '') {
                        $paths[] = $nextPrefix;
                    }
                    $containsBlockBuilder = true;
                }
            }
        }

        return $containsBlockBuilder;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     */
    private function stripRepeaterPrimaryKeys(
        array $nodes,
        Model $source,
        array &$state,
        ?string $prefix,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $items = PathResolver::get($state, $containerPath);
                if (! is_array($items)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                foreach ($items as $index => $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $blockType = $item[$typeKey] ?? null;
                    if (! is_string($blockType)) {
                        continue;
                    }

                    $block = $node->getBlock($blockType);
                    if ($block === null) {
                        continue;
                    }

                    $itemData = $item[$dataKey] ?? null;
                    if (! is_array($itemData)) {
                        continue;
                    }

                    /** @var array<string, mixed> $itemData */
                    $this->stripRepeaterPrimaryKeys($block->getSchema(), $source, $itemData, null);
                    $item[$dataKey] = $itemData;
                    $items[$index] = $item;
                }

                PathResolver::set($state, $containerPath, $items);

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($state, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $keyName = $this->resolveRepeaterKeyName($node, $source) ?? 'id';
                $childNodes = [...$node->getChildren(), ...$node->getPivotSchema()];

                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    unset($row['id'], $row[$keyName]);
                    /** @var array<string, mixed> $row */
                    $this->stripRepeaterPrimaryKeys($childNodes, $source, $row, null);
                    $rows[$index] = $row;
                }

                PathResolver::set($state, $containerPath, $rows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->stripRepeaterPrimaryKeys($node->getChildren(), $source, $state, $nextPrefix);
            }
        }
    }

    /**
     * Recursively collect unauthorized leaf/container paths within a node subtree,
     * respecting `Group::getPrefix()` and handling `canSee(false)` on fields and containers.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $paths
     */
    private function collectUnauthorizedNodePaths(
        array $nodes,
        array $authContext,
        ?string $prefix,
        array &$paths,
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $authContext)) {
                $this->recordUnauthorizedPaths($node, $prefix, $paths);

                continue;
            }

            if ($node instanceof BlockBuilder) {
                // Visible BlockBuilder items are stripped per block type by stripUnauthorizedRepeaterChildValues().
                continue;
            }

            if ($node instanceof Repeater) {
                // Visible repeater rows are stripped recursively by stripUnauthorizedRepeaterChildValues().
                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectUnauthorizedNodePaths($node->getChildren(), $authContext, $nextPrefix, $paths);
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $data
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

            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $items = PathResolver::get($data, $containerPath);
                if (! is_array($items)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $allowedBlocks = [];
                $unauthorizedByType = [];
                foreach ($node->getBlocks() as $block) {
                    if (! $block->canBeSeen($authContext)) {
                        continue;
                    }

                    $blockType = $block->getType();
                    $allowedBlocks[$blockType] = $block;
                    $blockUnauthorized = [];
                    $this->collectUnauthorizedNodePaths($block->getSchema(), $authContext, null, $blockUnauthorized);
                    $unauthorizedByType[$blockType] = $blockUnauthorized;
                }

                $filteredItems = [];
                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $itemType = $item[$typeKey] ?? null;
                    if (! is_string($itemType) || ! isset($allowedBlocks[$itemType])) {
                        continue;
                    }

                    $rawItemData = $item[$dataKey] ?? [];
                    /** @var array<string, mixed> $itemData */
                    $itemData = is_array($rawItemData) ? $rawItemData : [];

                    $childUnauthorized = $unauthorizedByType[$itemType];
                    if ($childUnauthorized !== []) {
                        /** @var array<string, mixed> $itemData */
                        $itemData = PathResolver::forgetAtPaths($itemData, $childUnauthorized);
                    }

                    $this->stripUnauthorizedRepeaterChildValues($allowedBlocks[$itemType]->getSchema(), $authContext, $itemData, null);
                    $item[$dataKey] = $itemData;
                    $filteredItems[] = $item;
                }

                PathResolver::set($data, $containerPath, $filteredItems);

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($data, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $repeaterNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                $childUnauthorized = [];
                $this->collectUnauthorizedNodePaths($repeaterNodes, $authContext, null, $childUnauthorized);

                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $rowData */
                    $rowData = $row;
                    if ($childUnauthorized !== []) {
                        /** @var array<string, mixed> $rowData */
                        $rowData = PathResolver::forgetAtPaths($rowData, $childUnauthorized);
                    }

                    $this->stripUnauthorizedRepeaterChildValues($repeaterNodes, $authContext, $rowData, null);
                    $rows[$index] = $rowData;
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
        int|string|null $tenantId,
        ?string $activeDraftId,
        bool $hasExplicitOverride,
    ): array {
        if (! class_exists(DraftManager::class) || ! $this->container->bound(DraftManager::class)) {
            return ['availableDrafts' => [], 'overrideValues' => null];
        }

        $manager = $this->container->make(DraftManager::class);

        $driver = $manager->driver($config->getDraftDriver());
        $draftKey = new DraftKey(
            formKey: $form->id(),
            ownerKey: $ownerKey,
            subjectId: $subjectId,
            tenantId: $tenantId,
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
                $overrideValues = $form->hydrateDraftPayload(
                    $activeDraft->payload,
                    $activeDraft->version,
                    FieldEncryption::scopeContext($draftKey->scopeHash()),
                );
            }
        }

        return [
            'availableDrafts' => $availableDrafts,
            'overrideValues' => $overrideValues,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array{savedAt: string|null, lastActiveStep: string|null, version: int, values: array<string, mixed>|stdClass}|null
     */
    private function loadPendingAutosave(
        AbstractForm $form,
        FormConfig $config,
        string $ownerKey,
        ?Model $subject,
        int|string|null $subjectId,
        int|string|null $tenantId,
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

        $driver = $manager->driver($config->getAutosaveDriver());
        $autosaveKey = new AutosaveKey(
            formKey: $form->id(),
            ownerKey: $ownerKey,
            subjectId: $subjectId,
            tenantId: $tenantId,
        );

        $record = $driver->find($autosaveKey);
        if ($record === null) {
            return null;
        }

        if (! $this->isAutosaveNewerThanModel($record->savedAt, $subject)) {
            return null;
        }

        $values = $form->hydrateDraftPayload(
            $record->payload,
            $record->version,
            FieldEncryption::scopeContext($autosaveKey->scopeHash()),
        );
        $this->stripUnauthorizedValuesFromNodes($nodes, $authContext, $values);

        return [
            'savedAt' => $this->formatTimestamp($record->savedAt),
            'lastActiveStep' => $record->lastActiveStep,
            'version' => $record->version,
            'values' => $values === [] ? new stdClass : $values,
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
     * @param  array<string, mixed>  $initialValues
     * @return list<int|string>
     */
    private function collectRepeaterFieldValues(
        array $initialValues,
        ?string $repeaterPath,
        string $fieldName,
        ?string $repeaterDataKey = null,
        ?string $repeaterTypeKey = null,
        ?string $repeaterBlockType = null,
    ): array {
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

            if ($repeaterDataKey !== null) {
                if ($repeaterTypeKey !== null && $repeaterBlockType !== null && ($row[$repeaterTypeKey] ?? null) !== $repeaterBlockType) {
                    continue;
                }

                $targetRow = $row[$repeaterDataKey] ?? null;
                if (! is_array($targetRow)) {
                    continue;
                }

                $raw = PathResolver::get($targetRow, $fieldName);
            } else {
                $raw = PathResolver::get($row, $fieldName);
            }

            foreach ($this->normalizeOptionValues($raw) as $val) {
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
     * @param  class-string<OptionProviderContract>  $providerClass
     */
    private function resolveOptionProvider(string $providerClass): OptionProviderContract
    {
        $instance = $this->container->make($providerClass);
        if (! $instance instanceof OptionProviderContract) {
            throw new \InvalidArgumentException("Option provider [{$providerClass}] must implement ".OptionProviderContract::class.'.');
        }

        return $instance;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function normalizeEmptyProps(array $node): array
    {
        if (array_key_exists('props', $node) && is_array($node['props']) && $node['props'] === []) {
            $node['props'] = new stdClass;
        }

        return $node;
    }

    /**
     * Deep-merge associative arrays while replacing indexed lists.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overlay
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
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeSeen(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeSeen')) {
            return $node->canBeSeen($context) !== false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $context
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

    /**
     * Parse and topologically sort FormConfig::getComputedVariables().
     *
     * @return list<array{name: string, expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>
     */
    private function serializeComputedVariables(FormConfig $config): array
    {
        $rawVariables = $config->getComputedVariables();
        if ($rawVariables === []) {
            return [];
        }

        $parser = $this->resolveFormulaParser();
        /** @var array<string, array{name: string, expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}> $parsed */
        $parsed = [];
        foreach ($rawVariables as $name => $expression) {
            $ast = $parser->parse($expression);
            $parsed[$name] = [
                'name' => $name,
                'expression' => $expression,
                'ast' => $ast->toArray(),
                'dependencies' => $ast->getDependencies(),
            ];
        }

        /** @var array<string, 0|1|2> $visitState */
        $visitState = [];
        /** @var list<string> $stack */
        $stack = [];
        /** @var list<array{name: string, expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}> $sorted */
        $sorted = [];

        foreach (array_keys($parsed) as $name) {
            $this->visitComputedVariable($name, $parsed, $visitState, $stack, $sorted);
        }

        return $sorted;
    }

    /**
     * @param  array<string, array{name: string, expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>  $parsed
     * @param  array<string, 0|1|2>  $visitState
     * @param  list<string>  $stack
     * @param  list<array{name: string, expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>  $sorted
     */
    private function visitComputedVariable(
        string $name,
        array $parsed,
        array &$visitState,
        array &$stack,
        array &$sorted,
    ): void {
        $state = $visitState[$name] ?? 0;
        if ($state === 2) {
            return;
        }

        if ($state === 1) {
            $cycleStart = array_search($name, $stack, true);
            $cycle = $cycleStart !== false
                ? [...array_slice($stack, $cycleStart), $name]
                : [$name, $name];

            throw FormulaException::circularVariable($name, $cycle);
        }

        $visitState[$name] = 1;
        $stack[] = $name;

        foreach ($parsed[$name]['dependencies']['variables'] as $dependency) {
            if ($dependency === $name) {
                throw FormulaException::circularVariable($name, [$name, $name]);
            }

            if (! array_key_exists($dependency, $parsed)) {
                continue;
            }

            $this->visitComputedVariable($dependency, $parsed, $visitState, $stack, $sorted);
        }

        array_pop($stack);
        $visitState[$name] = 2;
        $sorted[] = $parsed[$name];
    }

    /**
     * @param  array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>|null  $compiledFormulaAsts
     * @return array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}|null
     */
    private function serializeFieldFormula(FieldContract $node, string $trackingPath = '', ?array $compiledFormulaAsts = null): ?array
    {
        if (! $node instanceof AbstractField) {
            return null;
        }

        $expression = $node->getFormula();
        if ($expression === null) {
            return null;
        }

        if ($compiledFormulaAsts !== null && isset($compiledFormulaAsts[$trackingPath]) && $compiledFormulaAsts[$trackingPath]['expression'] === $expression) {
            return $compiledFormulaAsts[$trackingPath];
        }

        $ast = $this->resolveFormulaParser()->parse($expression);

        return [
            'expression' => $expression,
            'ast' => $ast->toArray(),
            'dependencies' => $ast->getDependencies(),
        ];
    }

    /**
     * @param  array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>|null  $compiledFormulaAsts
     * @return array{kind: 'field', source: string, map: array<int|string, mixed>|stdClass|null, fallback: mixed, showResetAction: bool}|array{kind: 'formula', expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}, showResetAction: bool}|null
     */
    private function serializeFieldDefaultFrom(FieldContract $node, string $trackingPath = '', ?array $compiledFormulaAsts = null): ?array
    {
        if (! $node instanceof AbstractField) {
            return null;
        }

        $defaultFrom = $node->getDefaultFrom();
        if ($defaultFrom === null) {
            return null;
        }

        if ($defaultFrom['kind'] === 'formula') {
            $cacheKey = "{$trackingPath}.__defaultFrom";
            if ($compiledFormulaAsts !== null && isset($compiledFormulaAsts[$cacheKey]) && $compiledFormulaAsts[$cacheKey]['expression'] === $defaultFrom['expression']) {
                $compiled = $compiledFormulaAsts[$cacheKey];

                return [
                    'kind' => 'formula',
                    'expression' => $compiled['expression'],
                    'ast' => $compiled['ast'],
                    'dependencies' => $compiled['dependencies'],
                    'showResetAction' => $defaultFrom['showResetAction'],
                ];
            }

            $ast = $this->resolveFormulaParser()->parse($defaultFrom['expression']);

            return [
                'kind' => 'formula',
                'expression' => $defaultFrom['expression'],
                'ast' => $ast->toArray(),
                'dependencies' => $ast->getDependencies(),
                'showResetAction' => $defaultFrom['showResetAction'],
            ];
        }

        return [
            'kind' => 'field',
            'source' => $defaultFrom['source'],
            'map' => $defaultFrom['map'] === [] ? new stdClass : $defaultFrom['map'],
            'fallback' => $defaultFrom['fallback'],
            'showResetAction' => $defaultFrom['showResetAction'],
        ];
    }

    /**
     * Resolve raw schema nodes, effective version, and driver fingerprint without recursing through PhpSchemaDriver.
     *
     * @return array{0: list<NodeContract>, 1: int, 2: string}
     */
    private function resolveSchemaSource(AbstractForm $form, FormConfig $config, int|string|null $tenantId): array
    {
        $driverOverride = $config->getSchemaDriver();
        $defaultDriver = $this->readConfigString('form-builder.schema.driver', 'php');
        $effectiveDriver = ($driverOverride !== null && $driverOverride !== '') ? $driverOverride : $defaultDriver;

        if ($effectiveDriver !== 'php' && $this->container->bound(SchemaDefinitionResolver::class)) {
            $resolved = $this->container->make(SchemaDefinitionResolver::class)->resolve(
                form: $form,
                tenantId: $tenantId,
                driverOverride: $driverOverride,
            );

            return [
                $resolved['nodes'],
                $resolved['version'],
                $resolved['driverFingerprint'],
            ];
        }

        $nodes = $form->resolvedSchema();
        $fingerprint = (new PhpSchemaDriver)->fingerprint($form, $tenantId);

        return [$nodes, $form->version(), $fingerprint];
    }

    /**
     * Resolve or compile the static, user-independent CompiledSchemaBlueprint when caching is active.
     *
     * @param  list<NodeContract>  $rawNodes
     */
    private function resolveCompiledBlueprint(
        AbstractForm $form,
        FormConfig $config,
        array $rawNodes,
        int $version,
        string $driverFingerprint,
    ): ?CompiledSchemaBlueprint {
        $globalCache = $this->container->bound(SchemaCache::class)
            ? $this->container->make(SchemaCache::class)
            : null;
        $formOverride = $config->getCacheableOverride();
        $enabled = $formOverride ?? ($globalCache?->isEnabled() ?? false);

        if (! $enabled) {
            return null;
        }

        $cache = $globalCache;
        if ($cache === null || ($formOverride === true && ! $cache->isEnabled())) {
            if (! $this->container->bound('cache')) {
                return null;
            }

            $configRepo = $this->container->bound('config') ? $this->container->make('config') : null;
            $cache = new SchemaCache(
                cacheFactory: $this->container->make('cache'),
                config: $configRepo instanceof ConfigRepository ? $configRepo : null,
                enabled: true,
            );
        }

        $locale = $this->resolveLocale();

        return $cache->remember(
            formClass: $form::class,
            version: $version,
            locale: $locale,
            driverFingerprint: $driverFingerprint,
            compiler: function () use ($form, $config, $rawNodes, $version, $locale, $driverFingerprint): CompiledSchemaBlueprint {
                $computedVariables = $this->serializeComputedVariables($config);
                /** @var array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}> $formulaAsts */
                $formulaAsts = [];
                /** @var array<string, array<string, mixed>> $conditionAsts */
                $conditionAsts = [];
                $staticNodes = $this->compileStaticNodes($rawNodes, null, $formulaAsts, $conditionAsts);

                return new CompiledSchemaBlueprint(
                    nodes: $staticNodes,
                    computedVariables: $computedVariables,
                    formulaAsts: $formulaAsts,
                    conditionAsts: $conditionAsts,
                    driverFingerprint: $driverFingerprint,
                    formClass: $form::class,
                    formKey: $form->id(),
                    version: $version,
                    locale: $locale,
                    schemaHash: CompiledSchemaBlueprint::computeSchemaHash(
                        nodes: $staticNodes,
                        computedVariables: $computedVariables,
                        formulaAsts: $formulaAsts,
                        conditionAsts: $conditionAsts,
                    ),
                );
            },
        );
    }

    /**
     * Extract strictly static node metadata and precompiled ASTs safe for cross-user caching.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, array{expression: string, ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}>  $formulaAsts
     * @param  array<string, array<string, mixed>>  $conditionAsts
     * @return list<array<string, mixed>>
     */
    private function compileStaticNodes(
        array $nodes,
        ?string $trackingPrefix,
        array &$formulaAsts,
        array &$conditionAsts,
    ): array {
        $compiled = [];

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($trackingPrefix, $node->getName());
                $dataKey = $node->getDataKey();
                $compiledBlocks = [];

                foreach ($node->getBlocks() as $block) {
                    $blockPrefix = "{$containerPath}.{$block->getType()}.{$dataKey}";
                    $visible = $block->getVisibleCondition()?->toArray();
                    if ($visible !== null) {
                        $conditionAsts["{$containerPath}.__block:{$block->getType()}"] = ['visible' => $visible];
                    }

                    $compiledBlocks[] = [
                        'type' => $block->getType(),
                        'label' => $block->getLabel(),
                        'description' => $block->getDescription(),
                        'icon' => $block->getIcon(),
                        'maxInstances' => $block->getMaxInstances(),
                        'conditions' => ['visible' => $visible],
                        'children' => $this->compileStaticNodes($block->getSchema(), $blockPrefix, $formulaAsts, $conditionAsts),
                    ];
                }

                $compiled[] = [
                    'nodeType' => 'container',
                    'component' => $node->getComponent(),
                    'name' => $node->getName(),
                    'path' => $containerPath,
                    'blocks' => $compiledBlocks,
                ];

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($trackingPrefix, $node->getName());
                $compiled[] = [
                    'nodeType' => 'container',
                    'component' => $node->getComponent(),
                    'name' => $node->getName(),
                    'path' => $containerPath,
                    'children' => $this->compileStaticNodes([...$node->getChildren(), ...$node->getPivotSchema()], $containerPath, $formulaAsts, $conditionAsts),
                ];

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;
                $containerPath = $groupPrefix !== null && $groupPrefix !== ''
                    ? $nextPrefix
                    : $this->joinPath($trackingPrefix, $node->getName());

                $compiled[] = [
                    'nodeType' => 'container',
                    'component' => $node instanceof AbstractContainer ? $node->getComponent() : 'container',
                    'name' => $node->getName(),
                    'path' => $containerPath,
                    'children' => $this->compileStaticNodes($node->getChildren(), $nextPrefix, $formulaAsts, $conditionAsts),
                ];

                continue;
            }

            if ($node instanceof AbstractDisplayElement) {
                $displayPath = $this->joinPath($trackingPrefix, $node->getName());
                $compiled[] = [
                    'nodeType' => 'display',
                    'component' => $node->getComponent(),
                    'name' => $node->getName(),
                    'path' => $displayPath,
                ];

                continue;
            }

            if ($node instanceof FieldContract) {
                $fieldPath = $this->joinPath($trackingPrefix, $node->getName());

                if ($node instanceof AbstractField) {
                    $formula = $this->serializeFieldFormula($node, $fieldPath);
                    if ($formula !== null) {
                        $formulaAsts[$fieldPath] = $formula;
                    }

                    $defaultFrom = $this->serializeFieldDefaultFrom($node, $fieldPath);
                    if ($defaultFrom !== null && $defaultFrom['kind'] === 'formula') {
                        $formulaAsts["{$fieldPath}.__defaultFrom"] = [
                            'expression' => $defaultFrom['expression'],
                            'ast' => $defaultFrom['ast'],
                            'dependencies' => $defaultFrom['dependencies'],
                        ];
                    }

                    $conditionsMethod = new \ReflectionMethod($node, 'serializeConditions');
                    $conditions = $conditionsMethod->invoke($node);
                    if (
                        is_array($conditions)
                        && (
                            ($conditions['visible'] ?? null) !== null
                            || ($conditions['disabled'] ?? null) !== null
                            || ($conditions['readonly'] ?? null) !== null
                            || ($conditions['required'] ?? null) !== null
                        )
                    ) {
                        /** @var array<string, mixed> $conditions */
                        $conditionAsts[$fieldPath] = $conditions;
                    }
                }

                $compiled[] = [
                    'nodeType' => 'field',
                    'component' => $node->getComponent(),
                    'name' => $node->getName(),
                    'path' => $fieldPath,
                ];
            }
        }

        return $compiled;
    }

    /**
     * Immutably prune nodes, containers, and blocks failing FeatureFlagGate checks and record their paths.
     *
     * @param  list<NodeContract>  $nodes
     * @param  list<string>  $prunedPaths
     * @return list<NodeContract>
     */
    private function pruneFeatureGatedNodes(
        array $nodes,
        FeatureFlagGate $gate,
        mixed $scope,
        ?string $prefix,
        array &$prunedPaths,
    ): array {
        $kept = [];

        foreach ($nodes as $node) {
            if (! $this->nodePassesFeatureFlag($node, $gate, $scope)) {
                $this->recordUnauthorizedPaths($node, $prefix, $prunedPaths);

                continue;
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $blockPrefix = "{$containerPath}.*.{$node->getDataKey()}";
                /** @var list<BlockContract> $keptBlocks */
                $keptBlocks = [];

                foreach ($node->getBlocks() as $block) {
                    if (! $this->blockPassesFeatureFlag($block, $gate, $scope)) {
                        continue;
                    }

                    $blockChildren = $this->pruneFeatureGatedNodes($block->getSchema(), $gate, $scope, $blockPrefix, $prunedPaths);
                    $keptBlocks[] = $block instanceof Block
                        ? $block->withSchema($blockChildren)
                        : $block;
                }

                $clone = clone $node;
                $clone->blocks($keptBlocks);
                $kept[] = $clone;

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPrefix = $this->joinPath($prefix, $node->getName()).'.*';
                $prunedChildren = $this->pruneFeatureGatedNodes($node->getChildren(), $gate, $scope, $repeaterPrefix, $prunedPaths);
                $prunedPivot = $this->pruneFeatureGatedNodes($node->getPivotSchema(), $gate, $scope, $repeaterPrefix, $prunedPaths);
                $clone = $node->withChildren($prunedChildren);
                $clone->pivotSchema($prunedPivot);
                $kept[] = $clone;

                continue;
            }

            if ($node instanceof AbstractContainer) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $kept[] = $node->withChildren(
                    $this->pruneFeatureGatedNodes($node->getChildren(), $gate, $scope, $nextPrefix, $prunedPaths),
                );

                continue;
            }

            $kept[] = $node;
        }

        return $kept;
    }

    private function nodePassesFeatureFlag(NodeContract $node, FeatureFlagGate $gate, mixed $scope): bool
    {
        if (! method_exists($node, 'getFeatureFlag')) {
            return true;
        }

        $flag = $node->getFeatureFlag();
        if ($flag === null || $flag === []) {
            return true;
        }

        $negated = method_exists($node, 'isFeatureFlagNegated') && $node->isFeatureFlagNegated() === true;

        return $gate->allows($flag, $negated, $scope);
    }

    private function blockPassesFeatureFlag(BlockContract $block, FeatureFlagGate $gate, mixed $scope): bool
    {
        if (! method_exists($block, 'getFeatureFlag')) {
            return true;
        }

        $flag = $block->getFeatureFlag();
        if ($flag === null || $flag === []) {
            return true;
        }

        $negated = method_exists($block, 'isFeatureFlagNegated') && $block->isFeatureFlagNegated() === true;

        return $gate->allows($flag, $negated, $scope);
    }

    /**
     * @return array{
     *     drivers: list<string>,
     *     honeypot: array{fieldName: string, tokenField: string, token: string}|null,
     *     captcha: array{provider: string, siteKey: string, version?: 'v2'|'v3', action?: string}|null
     * }|null
     */
    private function serializeSpamConfig(string $formId, FormConfig $config): ?array
    {
        $spamConfig = $config->getSpamConfig();
        $drivers = [];

        if ($spamConfig !== null) {
            $drivers = $spamConfig->hasActiveDrivers() ? $spamConfig->drivers : [];
        } else {
            $globalSpam = $this->readConfigString('form-builder.spam.default', 'null');
            if ($globalSpam !== 'null') {
                $drivers = [$globalSpam];
            }
        }

        if ($drivers === [] || ! $this->container->bound(SpamGuard::class)) {
            return null;
        }

        return $this->container->make(SpamGuard::class)->serializeClientConfig(
            formKey: $formId,
            drivers: $drivers,
            overrides: $config->getSpamOverrides(),
        );
    }

    private function isTelemetryEnabledForForm(FormConfig $config): bool
    {
        $formOverride = $config->getTelemetryEnabledOverride();
        $driverName = $config->getTelemetryDriver();
        $globalDriver = $this->readConfigString('form-builder.telemetry.driver', 'null');
        $effectiveDriver = ($driverName !== null && $driverName !== '') ? $driverName : $globalDriver;

        return $formOverride ?? ($effectiveDriver !== 'null');
    }

    private function readConfigString(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private function resolveLocale(): string
    {
        if ($this->container instanceof Application) {
            return $this->container->getLocale();
        }

        return $this->readConfigString('app.locale', 'en');
    }

    /**
     * @param  list<string>  $repeaterFramePrefixes
     * @param  array<string, bool>  $fieldEditability
     * @param  array<string, array{provider: class-string<LookupProviderContract>, mapsTo: list<string>}>  $allowedLookups
     * @return array{endpoint: string, trigger: string, buttonLabel: string, mapsTo: list<string>, dependsOn: list<string>, overwriteDirty: bool, debounceMs: int, minChars: int}|null
     */
    private function serializeFieldLookup(
        FieldContract $node,
        bool $fieldCanEdit,
        string $trackingPath,
        string $formId,
        string $routePrefix,
        array $repeaterFramePrefixes,
        array $fieldEditability,
        array &$allowedLookups,
    ): ?array {
        if (! $node instanceof AbstractField || ! $fieldCanEdit) {
            return null;
        }

        $lookup = $node->getLookup();
        if ($lookup === null) {
            return null;
        }

        $prunedMapsTo = [];
        foreach ($lookup['mapsTo'] as $target) {
            $resolvedTarget = PathResolver::resolveAbsolutePath($target, $repeaterFramePrefixes);
            if ($resolvedTarget === null) {
                continue;
            }

            $normalizedTarget = preg_replace('/\.\d+(?=\.)/', '', $resolvedTarget) ?? $resolvedTarget;
            $isEditable = array_key_exists($resolvedTarget, $fieldEditability)
                ? $fieldEditability[$resolvedTarget] === true
                : (array_key_exists($normalizedTarget, $fieldEditability) && $fieldEditability[$normalizedTarget] === true);

            if (! $isEditable) {
                continue;
            }

            $prunedMapsTo[] = $target;
        }

        if ($prunedMapsTo === []) {
            return null;
        }

        $provider = $lookup['provider'];
        $providerClass = $provider instanceof LookupProviderContract ? $provider::class : $provider;

        $allowedLookups[$trackingPath] = [
            'provider' => $providerClass,
            'mapsTo' => $prunedMapsTo,
        ];

        $rawButtonLabel = $lookup['buttonLabel'];
        $buttonLabel = $rawButtonLabel !== null && $rawButtonLabel !== ''
            ? $this->resolveFieldLocalizedString($node, $rawButtonLabel)
            : 'Lookup';

        return [
            'endpoint' => "/{$routePrefix}/{$formId}/fields/{$trackingPath}/lookup",
            'trigger' => $lookup['trigger']->value,
            'buttonLabel' => $buttonLabel,
            'mapsTo' => $prunedMapsTo,
            'dependsOn' => $lookup['dependsOn'],
            'overwriteDirty' => $lookup['overwriteDirty'],
            'debounceMs' => $lookup['debounceMs'],
            'minChars' => $lookup['minChars'],
        ];
    }

    /**
     * @param  array<string, class-string<AbstractForm>>  $allowedCreateForms
     * @return array{formId: string, endpoint: string, schemaToken: string, buttonLabel: string, modalTitle: string, prefillField: string|null, modalSize: string, modalMode: string}|null
     */
    private function serializeCreateOptionForm(
        FieldContract $node,
        bool $fieldCanEdit,
        string $trackingPath,
        string $formId,
        string $routePrefix,
        string $ownerKey,
        int|string|null $tenantId,
        int $issuedAt,
        int $ttlMinutes,
        array &$allowedCreateForms,
    ): ?array {
        if (! $node instanceof AbstractOptionField || ! $fieldCanEdit) {
            return null;
        }

        $createConfig = $node->getCreateOptionForm();
        if ($createConfig === null) {
            return null;
        }

        $childFormClass = $createConfig['formClass'];
        $childForm = $this->container->make($childFormClass);
        if (! $childForm instanceof AbstractForm) {
            throw new \InvalidArgumentException("Create option form [{$childFormClass}] must extend ".AbstractForm::class.'.');
        }

        $childFormId = $childForm->id();
        $allowedCreateForms[$trackingPath] = $childFormClass;

        $schemaToken = ContextSigner::issue(new ContextTokenPayload(
            v: 1,
            purpose: 'schema_load',
            formClass: $childFormClass,
            formId: $childFormId,
            version: $childForm->version(),
            subjectType: null,
            subjectId: null,
            tenantId: $tenantId,
            ownerKey: $ownerKey,
            idempotencyKey: (string) Str::uuid(),
            optimisticLockHash: null,
            allowedProviders: [],
            allowedUploads: [],
            issuedAt: $issuedAt,
            expiresAt: $issuedAt + ($ttlMinutes * 60),
            meta: [
                'createOptionForm' => true,
                'parentFormId' => $formId,
                'parentFieldPath' => $trackingPath,
            ],
        ));

        $rawButtonLabel = $createConfig['buttonLabel'];
        $buttonLabel = $rawButtonLabel !== null && $rawButtonLabel !== ''
            ? $this->resolveFieldLocalizedString($node, $rawButtonLabel)
            : '+ Create new';

        $rawModalTitle = $createConfig['modalTitle'];
        $modalTitle = $rawModalTitle !== null && $rawModalTitle !== ''
            ? $this->resolveFieldLocalizedString($node, $rawModalTitle)
            : 'Create new';

        $modalSize = $createConfig['modalSize'] ?? $childForm->getConfig()->getModal()['size'];
        $modalMode = $createConfig['modalMode'] ?? 'modal';

        return [
            'formId' => $childFormId,
            'endpoint' => "/{$routePrefix}/{$childFormId}/schema",
            'schemaToken' => $schemaToken,
            'buttonLabel' => $buttonLabel,
            'modalTitle' => $modalTitle,
            'prefillField' => $createConfig['prefillField'],
            'modalSize' => $modalSize,
            'modalMode' => $modalMode,
        ];
    }

    /**
     * Build a fail-closed authorization map of trackingPath => (canSee && canEdit)
     * across the full schema tree (including unauthorized subtrees) for lookup mapsTo pruning.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, bool>  $editability
     */
    private function collectFieldEditability(
        array $nodes,
        array $authContext,
        ?string $trackingPrefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        array &$editability,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! $this->nodeCanBeSeen($node, $authContext);

            if ($node instanceof ContainerContract) {
                $cannotEdit = $ancestorCannotEdit || ! $this->nodeCanBeEdited($node, $authContext);

                if ($node instanceof BlockBuilder) {
                    $containerPath = $this->joinPath($trackingPrefix, $node->getName());
                    $dataKey = $node->getDataKey();
                    foreach ($node->getBlocks() as $block) {
                        $this->collectFieldEditability(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            trackingPrefix: "{$containerPath}.{$block->getType()}.{$dataKey}",
                            ancestorCannotSee: $cannotSee || ! $block->canBeSeen($authContext),
                            ancestorCannotEdit: $cannotEdit,
                            editability: $editability,
                        );
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = $this->joinPath($trackingPrefix, $node->getName());
                    $this->collectFieldEditability(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        authContext: $authContext,
                        trackingPrefix: $containerPath,
                        ancestorCannotSee: $cannotSee,
                        ancestorCannotEdit: $cannotEdit,
                        editability: $editability,
                    );

                    continue;
                }

                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;

                $this->collectFieldEditability(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    trackingPrefix: $nextPrefix,
                    ancestorCannotSee: $cannotSee,
                    ancestorCannotEdit: $cannotEdit,
                    editability: $editability,
                );

                continue;
            }

            if ($node instanceof FieldContract) {
                $cannotEdit = $ancestorCannotEdit || ! $this->nodeCanBeEdited($node, $authContext);
                $path = $this->joinPath($trackingPrefix, $node->getName());
                if ($path !== '') {
                    $allowed = ! $cannotSee && ! $cannotEdit;
                    $editability[$path] = ($editability[$path] ?? true) && $allowed;
                }
            }
        }
    }

    /**
     * Prune Step jump rules targeting steps omitted from the serialized schema (e.g. canSee(false)).
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function pruneStepJumpTargets(array $nodes): array
    {
        /** @var array<string, true> $visibleStepNames */
        $visibleStepNames = [];
        $this->collectSerializedStepNames($nodes, $visibleStepNames);

        if ($visibleStepNames === []) {
            return $nodes;
        }

        return $this->filterSerializedStepJumpRules($nodes, $visibleStepNames);
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, true>  $visibleStepNames
     */
    private function collectSerializedStepNames(array $nodes, array &$visibleStepNames): void
    {
        foreach ($nodes as $node) {
            if (($node['nodeType'] ?? null) !== 'container') {
                continue;
            }

            $component = $node['component'] ?? null;
            if ($component === 'repeater' || $component === 'table_repeater' || $component === 'block_builder') {
                continue;
            }

            if ($component === 'step') {
                $name = $node['name'] ?? null;
                if (is_string($name) && $name !== '') {
                    $visibleStepNames[$name] = true;
                }

                continue;
            }

            $children = $node['children'] ?? null;
            if (is_array($children)) {
                /** @var list<array<string, mixed>> $children */
                $this->collectSerializedStepNames($children, $visibleStepNames);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, true>  $visibleStepNames
     * @return list<array<string, mixed>>
     */
    private function filterSerializedStepJumpRules(array $nodes, array $visibleStepNames): array
    {
        $filtered = [];

        foreach ($nodes as $node) {
            if (($node['nodeType'] ?? null) === 'container') {
                $component = $node['component'] ?? null;

                if ($component === 'step') {
                    if (
                        isset($node['props'])
                        && is_array($node['props'])
                        && isset($node['props']['jumpRules'])
                        && is_array($node['props']['jumpRules'])
                    ) {
                        $keptRules = [];
                        foreach ($node['props']['jumpRules'] as $rule) {
                            if (! is_array($rule)) {
                                continue;
                            }

                            $ruleType = $rule['type'] ?? null;
                            if ($ruleType === 'end_early') {
                                $keptRules[] = $rule;

                                continue;
                            }

                            if ($ruleType === 'jump') {
                                $target = $rule['target'] ?? null;
                                if (is_string($target) && isset($visibleStepNames[$target])) {
                                    $keptRules[] = $rule;
                                }
                            }
                        }

                        $node['props']['jumpRules'] = $keptRules;
                    }
                } elseif (
                    $component !== 'repeater'
                    && $component !== 'table_repeater'
                    && $component !== 'block_builder'
                    && isset($node['children'])
                    && is_array($node['children'])
                ) {
                    /** @var list<array<string, mixed>> $children */
                    $children = $node['children'];
                    $node['children'] = $this->filterSerializedStepJumpRules($children, $visibleStepNames);
                }
            }

            $filtered[] = $node;
        }

        return $filtered;
    }

    private function resolveFieldLocalizedString(AbstractField $field, string $value): string
    {
        if (! $field->shouldTranslateLabel() || $value === '' || ! $this->container->bound('translator')) {
            return $value;
        }

        $translator = $this->container->make('translator');
        $translated = $translator->get($value, [], $field->getLocale());

        return is_string($translated) ? $translated : $value;
    }

    private function resolveFormulaParser(): FormulaParser
    {
        if ($this->formulaParser !== null) {
            return $this->formulaParser;
        }

        if ($this->container->bound(FormulaParser::class)) {
            return $this->container->make(FormulaParser::class);
        }

        return new FormulaParser;
    }

    private function resolveTenantContext(): TenantContext
    {
        if ($this->container->bound(TenantContext::class)) {
            return $this->container->make(TenantContext::class);
        }

        return new TenantContext($this->container);
    }

    private function contextTtlMinutes(): int
    {
        if (! $this->container->bound('config')) {
            return 240;
        }

        $config = $this->container->make('config');

        $ttl = $config->get('form-builder.security.context_ttl_minutes', 240);

        return is_int($ttl) && $ttl > 0 ? $ttl : (is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 240);
    }
}
