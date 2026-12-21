<?php

declare(strict_types=1);

namespace Eidos\Forms\Mcp;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Export\JsonSchemaExporter;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Security\SpamGuard;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Validation\FormValidator;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use stdClass;

/**
 * Draft-only MCP tool executor.
 *
 * Security invariant: never calls `AbstractForm::submit()` or `AbstractForm::handle()`.
 *
 * @phpstan-type EffectiveSchema array{
 *     rawNodes: list<NodeContract>,
 *     nodes: list<NodeContract>,
 *     config: FormConfig,
 *     version: int,
 *     driverFingerprint: string,
 *     prunedPaths: list<string>,
 *     featureGate: FeatureFlagGate|null,
 *     featureScope: mixed,
 * }
 */
final class McpDraftTool
{
    /** @var list<string> */
    private const FORBIDDEN_PATH_SEGMENTS = ['__proto__', 'constructor', 'prototype'];

    public function __construct(
        private readonly McpToolRegistry $toolRegistry,
        private readonly SchemaSerializer $serializer,
        private readonly JsonSchemaExporter $exporter,
        private readonly HiddenStateCleaner $cleaner,
        private readonly FormValidator $validator,
        private readonly DraftManager $drafts,
        private readonly TenantContext $tenantContext,
        private readonly SpamGuard $spamGuard,
        private readonly Container $container,
    ) {}

    /**
     * List MCP-exposed forms accessible under the given auth context.
     *
     * @param  array<string, mixed>  $authContext
     * @return list<array{formKey: string, title: string, version: int, description: string|null}>
     */
    public function listForms(array $authContext): array
    {
        $request = ($authContext['request'] ?? null) instanceof Request ? $authContext['request'] : null;
        $forms = [];

        foreach ($this->toolRegistry->exposedForms($request, $authContext) as $entry) {
            $forms[] = [
                'formKey' => $entry['formKey'],
                'title' => $this->toolRegistry->resolveFormTitle($entry['form'], $entry['formKey']),
                'version' => $entry['version'],
                'description' => $entry['config']->getMcpDescription(),
            ];
        }

        return $forms;
    }

    /**
     * Describe an exposed form with Draft 2020-12 JSON Schema (sensitive, hidden, and feature-pruned fields omitted).
     *
     * @return array{
     *     formKey: string,
     *     title: string,
     *     version: int,
     *     description: string|null,
     *     schema: array<string, mixed>,
     *     fields: list<array{
     *         path: string,
     *         label: string,
     *         hint: string|null,
     *         component: string,
     *         required: bool,
     *         readOnly: bool,
     *         hasRemoteOptions: bool,
     *         dependsOn: list<string>,
     *     }>,
     *     humanReviewRequired: true,
     * }
     */
    public function describeForm(string $formKey, Request $request): array
    {
        $resolved = $this->resolveExposedOrFail($formKey, $request);
        $form = $resolved['form'];
        $authContext = $resolved['authContext'];
        $effective = $resolved['effective'];

        $jsonSchema = $this->exporter->exportJsonSchema($form, $request, includeSensitive: false);
        $allowedTree = [];
        $this->collectAllowedNodeTree($effective['nodes'], $authContext, $allowedTree);
        $this->filterJsonSchemaObject($jsonSchema, $allowedTree);

        $fields = [];
        $this->collectVisibleFieldMetadata(
            nodes: $effective['nodes'],
            authContext: $authContext,
            prefix: null,
            ancestorCannotEdit: false,
            fields: $fields,
        );

        return [
            'formKey' => $resolved['formKey'],
            'title' => $this->toolRegistry->resolveFormTitle($form, $resolved['formKey']),
            'version' => $effective['version'],
            'description' => $effective['config']->getMcpDescription(),
            'schema' => $jsonSchema,
            'fields' => $fields,
            'humanReviewRequired' => true,
        ];
    }

    /**
     * Query remote options for a visible, editable, non-sensitive option-provider field.
     *
     * @param  array<string, mixed>  $dependencies
     * @return array{
     *     data: list<array{
     *         value: string|int,
     *         label: string,
     *         description?: string,
     *         group?: string,
     *         disabled?: bool,
     *         meta?: array<string, mixed>,
     *     }>,
     *     meta: array{
     *         current_page: int,
     *         per_page: int,
     *         has_more: bool,
     *         total: int|null,
     *     },
     * }
     */
    public function queryOptions(
        string $formKey,
        string $fieldPath,
        string $search,
        array $dependencies,
        Request $request,
    ): array {
        $resolved = $this->resolveExposedOrFail($formKey, $request);
        $form = $resolved['form'];
        $authContext = $resolved['authContext'];
        $effective = $resolved['effective'];

        $normalizedTarget = $this->normalizeFieldPathOrFail($fieldPath);
        $match = $this->findFieldForOptions(
            nodes: $effective['nodes'],
            targetPath: $normalizedTarget,
            authContext: $authContext,
            prefix: null,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
        );

        if ($match === null) {
            throw $this->mcpException(
                'mcp_field_not_queryable',
                'form-builder::form-builder.errors.mcp_field_not_queryable',
                'Options cannot be queried for the requested field.',
                403,
            );
        }

        $field = $match['field'];
        if (
            ! $match['canSee']
            || ! $match['canEdit']
            || $field->isSensitive()
            || $field->isRedacted()
            || $field->isEncrypted()
            || ($field instanceof AbstractField && ($field->isReadonly() || $field->isDisabled()))
            || ! $field instanceof AbstractOptionField
        ) {
            throw $this->mcpException(
                'mcp_field_not_queryable',
                'form-builder::form-builder.errors.mcp_field_not_queryable',
                'Options cannot be queried for the requested field.',
                403,
            );
        }

        $providerOrClass = $field->getOptionProvider();
        if ($providerOrClass === null) {
            throw $this->mcpException(
                'mcp_field_not_queryable',
                'form-builder::form-builder.errors.mcp_field_not_queryable',
                'Options cannot be queried for the requested field.',
                403,
            );
        }

        $provider = $providerOrClass instanceof OptionProviderContract
            ? $providerOrClass
            : $this->container->make($providerOrClass);

        if (! $provider instanceof OptionProviderContract) {
            throw $this->mcpException(
                'mcp_field_not_queryable',
                'form-builder::form-builder.errors.mcp_field_not_queryable',
                'Options cannot be queried for the requested field.',
                403,
            );
        }

        $sanitizedDependencies = $dependencies;
        $this->serializer->stripUnauthorizedValuesWithEffective($effective, $authContext, $sanitizedDependencies);
        $allowedTree = [];
        $this->collectAllowedNodeTree($effective['nodes'], $authContext, $allowedTree);
        $sanitizedDependencies = $this->filterDataByAllowedTree($sanitizedDependencies, $allowedTree);

        $user = $request->user();
        $ownerKey = $this->resolveAuthenticatedOwnerKey($request);
        $tenantId = $this->tenantContext->resolve($request);
        $rawSubjectKey = $form->getRecord()?->getKey();
        $subjectId = is_int($rawSubjectKey) || is_string($rawSubjectKey) ? $rawSubjectKey : null;

        $optionContext = new OptionContext(
            formId: $resolved['formKey'],
            fieldPath: $match['path'],
            ownerKey: $ownerKey,
            subjectId: $subjectId,
            dependencies: $sanitizedDependencies,
            tenantId: $tenantId,
            user: $user instanceof Authenticatable ? $user : null,
            meta: ['source' => 'mcp'],
        );

        $query = new OptionQuery(
            search: mb_substr($search, 0, 255),
            page: 1,
            perPage: 20,
            dependencies: $sanitizedDependencies,
            selected: [],
            context: $optionContext,
        );

        return $provider->search($query)->toArray();
    }

    /**
     * Validate and save a draft for an exposed form. Never calls `submit()` or `handle()`.
     *
     * @param  array<string, mixed>  $values
     * @return array{
     *     valid: false,
     *     errors: array<string, list<string>>,
     *     humanReviewRequired: true,
     * }|array{
     *     draftId: string,
     *     formKey: string,
     *     valid: true,
     *     expiresAt: string|null,
     *     humanReviewRequired: true,
     * }
     */
    public function createDraft(string $formKey, array $values, ?string $label, Request $request): array
    {
        $resolved = $this->resolveExposedOrFail($formKey, $request);
        $form = $resolved['form'];
        $authContext = $resolved['authContext'];
        $effective = $resolved['effective'];
        $config = $effective['config'];
        $nodes = $effective['nodes'];

        $ownerKey = $this->resolveAuthenticatedOwnerKey($request);
        $tenantId = $this->tenantContext->resolve($request);
        $rawSubjectKey = $form->getRecord()?->getKey();
        $subjectId = is_int($rawSubjectKey) || is_string($rawSubjectKey) ? $rawSubjectKey : null;

        $internalKeys = $this->internalAndSpamKeys($config);
        $input = $this->stripInternalKeysAndMarkers($values, $internalKeys);

        $this->serializer->stripUnauthorizedValuesWithEffective($effective, $authContext, $input);
        $input = $this->cleaner->clean(
            nodes: $nodes,
            state: $input,
            originalState: [],
            context: $authContext,
            isSubmit: true,
        );

        $allowedTree = [];
        $this->collectAllowedNodeTree($nodes, $authContext, $allowedTree);
        $input = $this->filterDataByAllowedTree($input, $allowedTree);

        $user = $request->user();
        $optionContext = new OptionContext(
            formId: $resolved['formKey'],
            fieldPath: null,
            ownerKey: $ownerKey,
            subjectId: $subjectId,
            dependencies: $input,
            tenantId: $tenantId,
            user: $user instanceof Authenticatable ? $user : null,
            meta: ['source' => 'mcp'],
        );

        $validation = $this->validator->validate(
            nodes: $nodes,
            data: $input,
            formId: $resolved['formKey'],
            formMessages: $form->messages(),
            originalState: [],
            context: $authContext,
            bailByDefault: $config->bailsByDefault(),
            optionContext: $optionContext,
            isSubmit: true,
            computedVariables: $config->getComputedVariables(),
            today: CarbonImmutable::now($config->getTimezone())->toDateString(),
            formSoftRules: $form->softRules(),
            formSoftMessages: $form->softMessages(),
            formActionableMessages: $form->actionableMessages(),
            softValidationMode: $config->getSoftValidationMode(),
        );

        if (! $validation['valid']) {
            return [
                'valid' => false,
                'errors' => $validation['errors'],
                'humanReviewRequired' => true,
            ];
        }

        $draftValues = $this->stripInternalKeysAndMarkers($validation['data'], $internalKeys);
        $draftValues = $this->filterDataByAllowedTree($draftValues, $allowedTree);

        $excludedPaths = $this->serializer->collectSecurityPathsFromNodes(
            $effective['rawNodes'],
            static fn (FieldContract $field): bool => $field instanceof PasswordInput || $field->isExcludedFromDrafts(),
        );
        if ($excludedPaths !== []) {
            $draftValues = PathResolver::forgetAtPaths($draftValues, $excludedPaths);
        }

        $draftKey = new DraftKey(
            formKey: $resolved['formKey'],
            ownerKey: $ownerKey,
            subjectId: $subjectId,
            tenantId: $tenantId,
        );

        $encryptedPaths = $this->serializer->collectSecurityPathsFromNodes(
            $effective['rawNodes'],
            static fn (FieldContract $field): bool => $field->isEncrypted(),
        );
        $encryptionContext = FieldEncryption::scopeContext($draftKey->scopeHash());
        $encryptedPayload = FieldEncryption::encryptPayload($draftValues, $encryptedPaths, $encryptionContext);

        $driver = $this->drafts->driver($config->getDraftDriver());
        if (! $driver instanceof DraftDriverContract) {
            throw $this->mcpException(
                'mcp_internal_error',
                'form-builder::form-builder.errors.mcp_internal_error',
                'An internal error occurred while processing the MCP request.',
                500,
            );
        }

        $normalizedLabel = $label !== null ? trim($label) : null;
        if ($normalizedLabel === '') {
            $normalizedLabel = null;
        }

        $expiresAt = CarbonImmutable::now('UTC')->addDays($config->getDraftTtlDays());
        $record = $driver->save($draftKey, new DraftPayload(
            payload: $encryptedPayload,
            version: $effective['version'],
            draftId: null,
            label: $normalizedLabel,
            schemaHash: null,
            lastActiveStep: null,
            expiresAt: $expiresAt,
        ));

        return [
            'draftId' => $record->id,
            'formKey' => $resolved['formKey'],
            'valid' => true,
            'expiresAt' => $record->expiresAt?->setTimezone('UTC')->format(DateTimeInterface::ATOM),
            'humanReviewRequired' => true,
        ];
    }

    /**
     * @return array{
     *     formKey: string,
     *     form: AbstractForm,
     *     authContext: array<string, mixed>,
     *     effective: EffectiveSchema,
     * }
     */
    private function resolveExposedOrFail(string $formKey, Request $request): array
    {
        $resolved = $this->toolRegistry->resolveExposedForm($formKey, $request);
        if ($resolved === null) {
            throw $this->mcpException(
                'mcp_form_not_exposed',
                'form-builder::form-builder.errors.mcp_form_not_exposed',
                'The requested form is not found or not exposed to MCP.',
                404,
            );
        }

        $form = $resolved['form'];
        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $effective = $resolved['effective'] ?? $this->serializer->resolveEffectiveSchema($form, $request, $authContext);
        if (! $effective['config']->isExposedToMcp()) {
            throw $this->mcpException(
                'mcp_form_not_exposed',
                'form-builder::form-builder.errors.mcp_form_not_exposed',
                'The requested form is not found or not exposed to MCP.',
                404,
            );
        }

        return [
            'formKey' => $resolved['formKey'],
            'form' => $form,
            'authContext' => $authContext,
            'effective' => $effective,
        ];
    }

    private function resolveAuthenticatedOwnerKey(Request $request): string
    {
        if ($request->user() === null) {
            throw $this->mcpException(
                'mcp_unauthenticated',
                'form-builder::form-builder.errors.mcp_unauthenticated',
                'Authentication is required to access the MCP endpoint.',
                401,
            );
        }

        return ContextSigner::resolveOwnerKey($request);
    }

    /**
     * @return list<string>
     */
    private function internalAndSpamKeys(FormConfig $config): array
    {
        return array_values(array_unique([
            ...AbstractForm::INTERNAL_KEYS,
            ...$this->spamGuard->internalKeys($config->getSpamOverrides()),
        ]));
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $internalKeys
     * @return array<string, mixed>
     */
    private function stripInternalKeysAndMarkers(array $values, array $internalKeys): array
    {
        $withoutInternal = PathResolver::forgetAtPaths($values, $internalKeys);
        $stripped = FieldEncryption::stripMarkers($withoutInternal);
        if (! is_array($stripped)) {
            return [];
        }

        /** @var array<string, mixed> $result */
        $result = [];
        foreach ($stripped as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function normalizeFieldPathOrFail(string $fieldPath): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $fieldPath) === 1) {
            throw $this->mcpException(
                'mcp_invalid_params',
                'form-builder::form-builder.errors.mcp_invalid_params',
                'Invalid parameters for the requested MCP tool.',
                422,
            );
        }

        $trimmed = trim($fieldPath);
        if ($trimmed === '') {
            throw $this->mcpException(
                'mcp_invalid_params',
                'form-builder::form-builder.errors.mcp_invalid_params',
                'Invalid parameters for the requested MCP tool.',
                422,
            );
        }

        foreach (explode('.', $trimmed) as $segment) {
            if ($segment === '' || in_array($segment, self::FORBIDDEN_PATH_SEGMENTS, true)) {
                throw $this->mcpException(
                    'mcp_invalid_params',
                    'form-builder::form-builder.errors.mcp_invalid_params',
                    'Invalid parameters for the requested MCP tool.',
                    422,
                );
            }
        }

        $normalized = preg_replace('/\.\d+(?=\.|\z)/', '.*', $trimmed);

        return is_string($normalized) ? $normalized : $trimmed;
    }

    /**
     * Build a recursive allowlist map strictly from effective, visible nodes.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $tree
     */
    private function collectAllowedNodeTree(array $nodes, array $authContext, array &$tree): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof AbstractDisplayElement) {
                continue;
            }

            if (! $this->nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $name = $node->getName();
                if ($name === '' || in_array($name, AbstractForm::INTERNAL_KEYS, true)) {
                    continue;
                }

                /** @var array<string, array<string, mixed>> $blocks */
                $blocks = [];
                foreach ($node->getBlocks() as $block) {
                    if (! $block->canBeSeen($authContext)) {
                        continue;
                    }

                    $blockTree = [];
                    $this->collectAllowedNodeTree($block->getSchema(), $authContext, $blockTree);
                    $blocks[$block->getType()] = $blockTree;
                }

                $tree[$name] = [
                    'kind' => 'block_builder',
                    'typeKey' => $node->getTypeKey(),
                    'dataKey' => $node->getDataKey(),
                    'blocks' => $blocks,
                ];

                continue;
            }

            if ($node instanceof Repeater) {
                $name = $node->getName();
                if ($name === '' || in_array($name, AbstractForm::INTERNAL_KEYS, true)) {
                    continue;
                }

                $childrenTree = [];
                $this->collectAllowedNodeTree(
                    [...$node->getChildren(), ...$node->getPivotSchema()],
                    $authContext,
                    $childrenTree,
                );

                $tree[$name] = [
                    'kind' => 'repeater',
                    'children' => $childrenTree,
                ];

                continue;
            }

            if ($node instanceof ContainerContract) {
                $prefix = $node instanceof Group ? $node->getPrefix() : null;
                if ($prefix !== null && $prefix !== '') {
                    $segments = array_values(array_filter(
                        explode('.', $prefix),
                        static fn (string $segment): bool => $segment !== '',
                    ));
                    if ($segments === [] || $this->containsInternalSegment($segments)) {
                        continue;
                    }

                    $childTree = [];
                    $this->collectAllowedNodeTree($node->getChildren(), $authContext, $childTree);
                    $this->mergePrefixedObjectTree($tree, $segments, $childTree);

                    continue;
                }

                $this->collectAllowedNodeTree($node->getChildren(), $authContext, $tree);

                continue;
            }

            if ($node instanceof FieldContract) {
                $name = $node->getName();
                if ($name === '' || in_array($name, AbstractForm::INTERNAL_KEYS, true)) {
                    continue;
                }

                $tree[$name] = ['kind' => 'field'];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  list<string>  $segments
     * @param  array<string, mixed>  $children
     */
    private function mergePrefixedObjectTree(array &$target, array $segments, array $children): void
    {
        $segment = array_shift($segments);
        if ($segment === null || $segment === '') {
            return;
        }

        $existing = $target[$segment] ?? null;
        /** @var array<string, mixed> $existingChildren */
        $existingChildren = is_array($existing) && ($existing['kind'] ?? null) === 'object' && is_array($existing['children'] ?? null)
            ? $existing['children']
            : [];

        if ($segments !== []) {
            $this->mergePrefixedObjectTree($existingChildren, $segments, $children);
        } else {
            $existingChildren = $this->mergeAllowedMaps($existingChildren, $children);
        }

        $target[$segment] = [
            'kind' => 'object',
            'children' => $existingChildren,
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overlay
     * @return array<string, mixed>
     */
    private function mergeAllowedMaps(array $base, array $overlay): array
    {
        foreach ($overlay as $key => $entry) {
            if (
                isset($base[$key])
                && is_array($base[$key])
                && is_array($entry)
                && ($base[$key]['kind'] ?? null) === 'object'
                && ($entry['kind'] ?? null) === 'object'
                && is_array($base[$key]['children'] ?? null)
                && is_array($entry['children'] ?? null)
            ) {
                $base[$key] = [
                    'kind' => 'object',
                    'children' => $this->mergeAllowedMaps($base[$key]['children'], $entry['children']),
                ];

                continue;
            }

            $base[$key] = $entry;
        }

        return $base;
    }

    /**
     * Intersect an exported JSON Schema object in place against the effective visible node allowlist.
     *
     * @param  array<string, mixed>  $schemaObject
     * @param  array<string, mixed>  $allowedChildren
     */
    private function filterJsonSchemaObject(array &$schemaObject, array $allowedChildren): void
    {
        $rawProperties = $schemaObject['properties'] ?? null;
        if (! is_array($rawProperties)) {
            if (isset($schemaObject['required'])) {
                unset($schemaObject['required']);
            }

            return;
        }

        /** @var array<string, mixed> $keptProperties */
        $keptProperties = [];
        foreach ($rawProperties as $propKey => $propSchema) {
            if (! is_string($propKey) || ! array_key_exists($propKey, $allowedChildren)) {
                continue;
            }

            $entry = $allowedChildren[$propKey];
            if (! is_array($entry) || ! is_array($propSchema)) {
                continue;
            }

            $kind = $entry['kind'] ?? null;
            if ($kind === 'object' && is_array($entry['children'] ?? null)) {
                $this->filterJsonSchemaObject($propSchema, $entry['children']);
                $nestedProperties = $propSchema['properties'] ?? null;
                if ($nestedProperties instanceof stdClass || (is_array($nestedProperties) && $nestedProperties === [])) {
                    continue;
                }
            } elseif ($kind === 'repeater' && is_array($entry['children'] ?? null)) {
                if (isset($propSchema['items']) && is_array($propSchema['items'])) {
                    $itemsSchema = $propSchema['items'];
                    $this->filterJsonSchemaObject($itemsSchema, $entry['children']);
                    $propSchema['items'] = $itemsSchema;
                }
            } elseif ($kind === 'block_builder' && is_array($entry['blocks'] ?? null)) {
                $typeKey = is_string($entry['typeKey'] ?? null) ? $entry['typeKey'] : 'type';
                $dataKey = is_string($entry['dataKey'] ?? null) ? $entry['dataKey'] : 'data';
                if (
                    isset($propSchema['items'])
                    && is_array($propSchema['items'])
                    && isset($propSchema['items']['oneOf'])
                    && is_array($propSchema['items']['oneOf'])
                ) {
                    $keptBranches = [];
                    foreach ($propSchema['items']['oneOf'] as $branch) {
                        if (! is_array($branch)) {
                            continue;
                        }

                        $branchProps = $branch['properties'] ?? null;
                        $typeSchema = is_array($branchProps) ? ($branchProps[$typeKey] ?? null) : null;
                        $blockType = is_array($typeSchema) ? ($typeSchema['const'] ?? null) : null;
                        if (! is_string($blockType) || ! array_key_exists($blockType, $entry['blocks'])) {
                            continue;
                        }

                        $dataSchema = is_array($branchProps) ? ($branchProps[$dataKey] ?? null) : null;
                        if (is_array($branchProps) && is_array($dataSchema) && is_array($entry['blocks'][$blockType])) {
                            $this->filterJsonSchemaObject($dataSchema, $entry['blocks'][$blockType]);
                            $branchProps[$dataKey] = $dataSchema;
                            $branch['properties'] = $branchProps;
                        }

                        $keptBranches[] = $branch;
                    }

                    $propSchema['items']['oneOf'] = array_values($keptBranches);
                }
            }

            $keptProperties[$propKey] = $propSchema;
        }

        $schemaObject['properties'] = $keptProperties === [] ? new stdClass : $keptProperties;

        if (isset($schemaObject['required']) && is_array($schemaObject['required'])) {
            $filteredRequired = array_values(array_filter(
                $schemaObject['required'],
                static fn (mixed $key): bool => is_string($key) && array_key_exists($key, $keptProperties),
            ));

            if ($filteredRequired === []) {
                unset($schemaObject['required']);
            } else {
                $schemaObject['required'] = $filteredRequired;
            }
        }
    }

    /**
     * Strip undeclared top-level and nested object/repeater/block keys while preserving invalid scalar shapes for validation.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $allowedTree
     * @return array<string, mixed>
     */
    private function filterDataByAllowedTree(array $data, array $allowedTree): array
    {
        /** @var array<string, mixed> $filtered */
        $filtered = [];

        foreach ($data as $key => $value) {
            if (! array_key_exists($key, $allowedTree)) {
                continue;
            }

            $entry = $allowedTree[$key];
            if (! is_array($entry)) {
                continue;
            }

            $kind = $entry['kind'] ?? null;
            if ($kind === 'object' && is_array($value) && is_array($entry['children'] ?? null)) {
                /** @var array<string, mixed> $nested */
                $nested = $this->onlyStringKeys($value);
                $filtered[$key] = $this->filterDataByAllowedTree($nested, $entry['children']);

                continue;
            }

            if ($kind === 'repeater' && is_array($value) && is_array($entry['children'] ?? null)) {
                $rows = [];
                foreach ($value as $rowKey => $row) {
                    if (is_array($row)) {
                        /** @var array<string, mixed> $rowMap */
                        $rowMap = $this->onlyStringKeys($row);
                        $rows[$rowKey] = $this->filterDataByAllowedTree($rowMap, $entry['children']);
                    } else {
                        $rows[$rowKey] = $row;
                    }
                }
                $filtered[$key] = $rows;

                continue;
            }

            if ($kind === 'block_builder' && is_array($value) && is_array($entry['blocks'] ?? null)) {
                $typeKey = is_string($entry['typeKey'] ?? null) ? $entry['typeKey'] : 'type';
                $dataKey = is_string($entry['dataKey'] ?? null) ? $entry['dataKey'] : 'data';
                $rows = [];
                foreach ($value as $rowKey => $row) {
                    if (! is_array($row)) {
                        $rows[$rowKey] = $row;

                        continue;
                    }

                    $blockType = $row[$typeKey] ?? null;
                    if (! is_string($blockType) || ! array_key_exists($blockType, $entry['blocks'])) {
                        $rows[$rowKey] = $row;

                        continue;
                    }

                    $cleanRow = [$typeKey => $blockType];
                    $rawItemData = $row[$dataKey] ?? null;
                    if (is_array($rawItemData) && is_array($entry['blocks'][$blockType])) {
                        /** @var array<string, mixed> $itemDataMap */
                        $itemDataMap = $this->onlyStringKeys($rawItemData);
                        $cleanRow[$dataKey] = $this->filterDataByAllowedTree($itemDataMap, $entry['blocks'][$blockType]);
                    } elseif (array_key_exists($dataKey, $row)) {
                        $cleanRow[$dataKey] = $rawItemData;
                    }

                    $rows[$rowKey] = $cleanRow;
                }
                $filtered[$key] = $rows;

                continue;
            }

            $filtered[$key] = $value;
        }

        return $filtered;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<array{
     *     path: string,
     *     label: string,
     *     hint: string|null,
     *     component: string,
     *     required: bool,
     *     readOnly: bool,
     *     hasRemoteOptions: bool,
     *     dependsOn: list<string>,
     * }>  $fields
     */
    private function collectVisibleFieldMetadata(
        array $nodes,
        array $authContext,
        ?string $prefix,
        bool $ancestorCannotEdit,
        array &$fields,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof AbstractDisplayElement) {
                continue;
            }

            if (! $this->nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $name = $node->getName();
                if ($name === '' || in_array($name, AbstractForm::INTERNAL_KEYS, true)) {
                    continue;
                }

                $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext) && ! $node->isReadonly();
                $blockPrefix = $this->joinPath($prefix, $name).'.*.'.$node->getDataKey();

                foreach ($node->getBlocks() as $block) {
                    if (! $block->canBeSeen($authContext)) {
                        continue;
                    }

                    $this->collectVisibleFieldMetadata(
                        nodes: $block->getSchema(),
                        authContext: $authContext,
                        prefix: $blockPrefix,
                        ancestorCannotEdit: ! $canEdit,
                        fields: $fields,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $name = $node->getName();
                if ($name === '' || in_array($name, AbstractForm::INTERNAL_KEYS, true)) {
                    continue;
                }

                $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext) && ! $node->isReadonly();
                $repeaterPrefix = $this->joinPath($prefix, $name).'.*';

                $this->collectVisibleFieldMetadata(
                    nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                    authContext: $authContext,
                    prefix: $repeaterPrefix,
                    ancestorCannotEdit: ! $canEdit,
                    fields: $fields,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext);
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectVisibleFieldMetadata(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    prefix: $nextPrefix,
                    ancestorCannotEdit: ! $canEdit,
                    fields: $fields,
                );

                continue;
            }

            if ($node instanceof FieldContract) {
                $name = $node->getName();
                if ($name === '' || in_array($name, AbstractForm::INTERNAL_KEYS, true)) {
                    continue;
                }

                if ($node->isSensitive() || $node->isRedacted() || $node->isEncrypted()) {
                    continue;
                }

                $path = $this->joinPath($prefix, $name);
                $isReadonly = $ancestorCannotEdit
                    || ! $this->nodeCanBeEdited($node, $authContext)
                    || ($node instanceof AbstractField && ($node->isReadonly() || $node->isDisabled()));

                $fields[] = [
                    'path' => $path,
                    'label' => $node instanceof AbstractField ? $node->getLabel() : $name,
                    'hint' => $node instanceof AbstractField ? $node->getHint() : null,
                    'component' => $node->getComponent(),
                    'required' => $this->isFieldRequired($node),
                    'readOnly' => $isReadonly,
                    'hasRemoteOptions' => $node instanceof AbstractOptionField && $node->getOptionProvider() !== null,
                    'dependsOn' => $node instanceof AbstractOptionField ? $node->getDependsOn() : [],
                ];
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array{field: FieldContract, path: string, canSee: bool, canEdit: bool}|null
     */
    private function findFieldForOptions(
        array $nodes,
        string $targetPath,
        array $authContext,
        ?string $prefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
    ): ?array {
        foreach ($nodes as $node) {
            if ($node instanceof AbstractDisplayElement) {
                continue;
            }

            $nodeCanSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($node, $authContext);
            $nodeCanEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext);

            if ($node instanceof BlockBuilder) {
                $blockPrefix = $this->joinPath($prefix, $node->getName()).'.*.'.$node->getDataKey();
                $blockCanEdit = $nodeCanEdit && ! $node->isReadonly();
                foreach ($node->getBlocks() as $block) {
                    $found = $this->findFieldForOptions(
                        nodes: $block->getSchema(),
                        targetPath: $targetPath,
                        authContext: $authContext,
                        prefix: $blockPrefix,
                        ancestorCannotSee: ! $nodeCanSee || ! $block->canBeSeen($authContext),
                        ancestorCannotEdit: ! $blockCanEdit,
                    );
                    if ($found !== null) {
                        return $found;
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPrefix = $this->joinPath($prefix, $node->getName()).'.*';
                $repeaterCanEdit = $nodeCanEdit && ! $node->isReadonly();
                $found = $this->findFieldForOptions(
                    nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                    targetPath: $targetPath,
                    authContext: $authContext,
                    prefix: $repeaterPrefix,
                    ancestorCannotSee: ! $nodeCanSee,
                    ancestorCannotEdit: ! $repeaterCanEdit,
                );
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findFieldForOptions(
                    nodes: $node->getChildren(),
                    targetPath: $targetPath,
                    authContext: $authContext,
                    prefix: $nextPrefix,
                    ancestorCannotSee: ! $nodeCanSee,
                    ancestorCannotEdit: ! $nodeCanEdit,
                );
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = $this->joinPath($prefix, $node->getName());
                if ($path === $targetPath) {
                    return [
                        'field' => $node,
                        'path' => $path,
                        'canSee' => $nodeCanSee,
                        'canEdit' => $nodeCanEdit,
                    ];
                }
            }
        }

        return null;
    }

    private function isFieldRequired(FieldContract $field): bool
    {
        foreach ($field->getRules([]) as $rule) {
            if (is_string($rule) && strtolower(trim($rule)) === 'required') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $segments
     */
    private function containsInternalSegment(array $segments): bool
    {
        foreach ($segments as $segment) {
            if (in_array($segment, AbstractForm::INTERNAL_KEYS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @return array<string, mixed>
     */
    private function onlyStringKeys(array $data): array
    {
        /** @var array<string, mixed> $result */
        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function joinPath(?string $prefix, string $segment): string
    {
        if ($prefix === null || $prefix === '') {
            return $segment;
        }

        return "{$prefix}.{$segment}";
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

    private function mcpException(string $errorCode, string $translationKey, string $fallback, int $statusCode): FormBuilderException
    {
        $translated = trans($translationKey);

        return new FormBuilderException(
            message: is_string($translated) ? $translated : $fallback,
            errorCode: $errorCode,
            statusCode: $statusCode,
        );
    }
}
