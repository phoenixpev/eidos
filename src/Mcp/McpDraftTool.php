<?php

declare(strict_types=1);

namespace Eidos\Forms\Mcp;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Conditions\HiddenStateCleaner;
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
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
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
        private readonly McpSchemaInspector $inspector = new McpSchemaInspector,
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

        $jsonSchema = $this->exporter->exportJsonSchema(
            form: $form,
            request: $request,
            includeSensitive: false,
            nodes: $effective['nodes'],
            version: $effective['version'],
        );

        $fields = $this->inspector->collectVisibleFieldMetadata($effective['nodes'], $authContext);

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
        $match = $this->inspector->findFieldForOptions($effective['nodes'], $normalizedTarget, $authContext);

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

        $internalKeys = $this->internalAndSpamKeys($effective['config']);
        $sanitizedDependencies = $this->inspector->stripInternalKeysAndMarkers($dependencies, $internalKeys);
        $this->serializer->stripUnauthorizedValuesWithEffective($effective, $authContext, $sanitizedDependencies);
        $allowedTree = $this->inspector->collectAllowedNodeTree($effective['nodes'], $authContext);
        $sanitizedDependencies = $this->inspector->filterDataByAllowedTree(
            $sanitizedDependencies,
            $allowedTree,
            dropInvalidBlockRows: true,
        );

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
        $input = $this->inspector->stripInternalKeysAndMarkers($values, $internalKeys);

        $this->serializer->stripUnauthorizedValuesWithEffective($effective, $authContext, $input);
        $input = $this->cleaner->clean(
            nodes: $nodes,
            state: $input,
            originalState: [],
            context: $authContext,
            isSubmit: true,
        );

        $allowedTree = $this->inspector->collectAllowedNodeTree($nodes, $authContext);
        $input = $this->inspector->filterDataByAllowedTree($input, $allowedTree);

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

        $draftValues = $this->inspector->stripInternalKeysAndMarkers($validation['data'], $internalKeys);
        $draftValues = $this->inspector->filterDataByAllowedTree($draftValues, $allowedTree);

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
            if ($segment === '' || in_array($segment, McpSchemaInspector::FORBIDDEN_PATH_SEGMENTS, true)) {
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

    private function mcpException(string $errorCode, string $translationKey, string $fallback, int $statusCode): FormBuilderException
    {
        $translated = trans($translationKey);
        $message = is_string($translated) && $translated !== '' && $translated !== $translationKey
            ? $translated
            : $fallback;

        return new FormBuilderException(
            message: $message,
            errorCode: $errorCode,
            statusCode: $statusCode,
        );
    }
}
