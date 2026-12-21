<?php

declare(strict_types=1);

namespace Eidos\Forms\Export;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Eidos\Forms\Casts\EnumCast;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\DateTimePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\HiddenInput;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\SegmentedControl;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\TimePicker;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use stdClass;

final class JsonSchemaExporter
{
    public const JSON_SCHEMA_DRAFT = 'https://json-schema.org/draft/2020-12/schema';

    public const OPENAPI_VERSION = '3.1.0';

    /**
     * Default internal transport keys matching AbstractForm::INTERNAL_KEYS.
     *
     * @var list<string>
     */
    public const DEFAULT_INTERNAL_KEYS = AbstractForm::INTERNAL_KEYS;

    private const TEMP_UPLOAD_TOKEN_PATTERN = '^tmp_[0-9a-fA-F-]{36}$';

    public function __construct(
        private readonly LaravelRuleMapper $ruleMapper = new LaravelRuleMapper,
    ) {}

    /**
     * Export an AbstractForm as a Draft 2020-12 JSON Schema object.
     * Sensitive/redacted/encrypted fields are omitted by default (OQ #1).
     *
     * @param  list<string>|null  $internalKeys
     * @param  list<NodeContract>|null  $nodes
     * @return array<string, mixed>
     */
    public function exportJsonSchema(
        AbstractForm $form,
        ?Request $request = null,
        bool $includeSensitive = false,
        ?array $internalKeys = null,
        ?array $nodes = null,
        ?int $version = null,
    ): array {
        $effectiveVersion = $version ?? $form->version();
        $objectSchema = $this->compileFormObjectSchema(
            form: $form,
            request: $request,
            includeSensitive: $includeSensitive,
            internalKeys: $internalKeys ?? self::DEFAULT_INTERNAL_KEYS,
            nodes: $nodes,
        );

        return [
            '$schema' => self::JSON_SCHEMA_DRAFT,
            '$id' => "urn:eidos:forms:{$form->id()}:v{$effectiveVersion}",
            ...$objectSchema,
        ];
    }

    /**
     * Export an AbstractForm payload schema suitable for OpenAPI 3.1.0 components.schemas.
     * Sensitive/redacted/encrypted fields are included as writeOnly: true by default
     * with default/examples always stripped (OQ #1).
     *
     * @param  list<string>|null  $internalKeys
     * @return array<string, mixed>
     */
    public function exportOpenApiSchema(
        AbstractForm $form,
        ?Request $request = null,
        bool $includeSensitive = true,
        ?array $internalKeys = null,
    ): array {
        return $this->compileFormObjectSchema(
            form: $form,
            request: $request,
            includeSensitive: $includeSensitive,
            internalKeys: $internalKeys ?? self::DEFAULT_INTERNAL_KEYS,
        );
    }

    /**
     * Export one or more forms as an OpenAPI 3.1.0 document (native Draft 2020-12 dialect).
     * Sensitive/redacted/encrypted fields are included as writeOnly: true by default
     * with default/examples always stripped (OQ #1).
     *
     * @param  list<AbstractForm>  $forms
     * @param  list<string>|null  $internalKeys
     * @return array<string, mixed>
     */
    public function exportOpenApiDocument(
        array $forms,
        ?Request $request = null,
        bool $includeSensitive = true,
        string $title = 'Eidos Forms API',
        string $apiVersion = '1.0.0',
        ?array $internalKeys = null,
    ): array {
        $paths = [];
        $schemas = [];
        /** @var array<string, string> $seenOperations */
        $seenOperations = [];

        foreach ($forms as $form) {
            $studlyId = $this->studlyFormId($form);
            $schemaName = "{$studlyId}Payload";

            if (array_key_exists($schemaName, $schemas)) {
                throw new InvalidArgumentException("Duplicate OpenAPI schema name [{$schemaName}] for form [{$form->id()}].");
            }

            $schemas[$schemaName] = $this->exportOpenApiSchema(
                form: $form,
                request: $request,
                includeSensitive: $includeSensitive,
                internalKeys: $internalKeys,
            );

            $config = $form->getConfig();
            $endpointUrl = trim($config->getEndpointUrl());
            if ($endpointUrl === '') {
                continue;
            }

            $pathKey = $this->normalizeOpenApiPath($endpointUrl);
            $method = strtolower($config->getEndpointMethod());
            $operationKey = strtoupper($method).' '.$pathKey;

            if (isset($seenOperations[$operationKey])) {
                throw new InvalidArgumentException(
                    "Duplicate OpenAPI operation [{$operationKey}] for form [{$form->id()}] (conflicts with form [{$seenOperations[$operationKey]}]).",
                );
            }

            $seenOperations[$operationKey] = $form->id();

            $responses = [
                '200' => [
                    'description' => 'Form submitted successfully.',
                ],
                '403' => [
                    'description' => 'Invalid or expired form context token.',
                    'content' => [
                        'application/json' => [
                            'schema' => ['$ref' => '#/components/schemas/ApiError'],
                        ],
                    ],
                ],
                '422' => [
                    'description' => 'Validation failed.',
                    'content' => [
                        'application/json' => [
                            'schema' => ['$ref' => '#/components/schemas/ValidationError'],
                        ],
                    ],
                ],
            ];

            if ($config->usesOptimisticLock()) {
                $responses['409'] = [
                    'description' => 'Optimistic lock conflict.',
                    'content' => [
                        'application/json' => [
                            'schema' => ['$ref' => '#/components/schemas/ApiError'],
                        ],
                    ],
                ];
            }

            $operation = [
                'operationId' => "submit{$studlyId}",
                'parameters' => [
                    ['$ref' => '#/components/parameters/FormContextTokenHeader'],
                ],
            ];

            if ($method !== 'get') {
                $operation['requestBody'] = [
                    'required' => true,
                    'content' => [
                        'application/json' => [
                            'schema' => ['$ref' => "#/components/schemas/{$schemaName}"],
                        ],
                    ],
                ];
            }

            $operation['responses'] = $responses;

            $paths[$pathKey][$method] = $operation;
        }

        $schemas['ValidationError'] = [
            'type' => 'object',
            'required' => ['message', 'errors'],
            'properties' => [
                'message' => ['type' => 'string'],
                'errors' => [
                    'type' => 'object',
                    'additionalProperties' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                ],
            ],
        ];

        $schemas['ApiError'] = [
            'type' => 'object',
            'required' => ['error', 'message'],
            'properties' => [
                'error' => ['type' => 'string'],
                'message' => ['type' => 'string'],
                'currentUpdatedAt' => ['type' => 'string'],
            ],
        ];

        return [
            'openapi' => self::OPENAPI_VERSION,
            'jsonSchemaDialect' => self::JSON_SCHEMA_DRAFT,
            'info' => [
                'title' => $title,
                'version' => $apiVersion,
            ],
            'paths' => $paths === [] ? new stdClass : $paths,
            'components' => [
                'parameters' => [
                    'FormContextTokenHeader' => [
                        'name' => 'X-Form-Context-Token',
                        'in' => 'header',
                        'required' => true,
                        'schema' => ['type' => 'string'],
                    ],
                ],
                'schemas' => $schemas,
            ],
        ];
    }

    /**
     * @param  list<string>  $internalKeys
     * @param  list<NodeContract>|null  $nodes
     * @return array<string, mixed>
     */
    private function compileFormObjectSchema(
        AbstractForm $form,
        ?Request $request,
        bool $includeSensitive,
        array $internalKeys,
        ?array $nodes = null,
    ): array {
        $authContext = [
            'user' => $request?->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $properties = [];
        $required = [];

        $this->collectNodes(
            nodes: $nodes ?? $form->resolvedSchema(),
            authContext: $authContext,
            includeSensitive: $includeSensitive,
            internalKeys: $internalKeys,
            ancestorCannotEdit: false,
            ancestorConditional: false,
            properties: $properties,
            required: $required,
        );

        $schema = [
            'title' => $this->resolveFormTitle($form),
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $properties === [] ? new stdClass : $properties,
        ];

        if ($required !== []) {
            $schema['required'] = array_values(array_unique($required));
        }

        return $schema;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $internalKeys
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     */
    private function collectNodes(
        array $nodes,
        array $authContext,
        bool $includeSensitive,
        array $internalKeys,
        bool $ancestorCannotEdit,
        bool $ancestorConditional,
        array &$properties,
        array &$required,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof AbstractDisplayElement) {
                continue;
            }

            if ($this->nodeCanBeSeen($node, $authContext) === false) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $this->collectBlockBuilder(
                    blockBuilder: $node,
                    authContext: $authContext,
                    includeSensitive: $includeSensitive,
                    internalKeys: $internalKeys,
                    ancestorCannotEdit: $ancestorCannotEdit,
                    ancestorConditional: $ancestorConditional,
                    properties: $properties,
                    required: $required,
                );

                continue;
            }

            if ($node instanceof Repeater) {
                $this->collectRepeater(
                    repeater: $node,
                    authContext: $authContext,
                    includeSensitive: $includeSensitive,
                    internalKeys: $internalKeys,
                    ancestorCannotEdit: $ancestorCannotEdit,
                    ancestorConditional: $ancestorConditional,
                    properties: $properties,
                    required: $required,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $containerCanEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext);
                $containerConditional = $ancestorConditional || $this->hasVisibilityCondition($node);

                $prefix = $node instanceof Group ? $node->getPrefix() : null;
                if ($prefix !== null && $prefix !== '') {
                    $segments = array_values(array_filter(
                        explode('.', $prefix),
                        static fn (string $segment): bool => $segment !== '',
                    ));

                    if ($segments === [] || $this->containsInternalKey($segments, $internalKeys)) {
                        continue;
                    }

                    $this->collectIntoPrefixedGroup(
                        segments: $segments,
                        children: $node->getChildren(),
                        authContext: $authContext,
                        includeSensitive: $includeSensitive,
                        internalKeys: $internalKeys,
                        groupCanEdit: $containerCanEdit,
                        groupConditional: $containerConditional,
                        groupLabel: $node->getLabel(),
                        groupDescription: $node->getDescription(),
                        properties: $properties,
                        required: $required,
                    );

                    continue;
                }

                $this->collectNodes(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    includeSensitive: $includeSensitive,
                    internalKeys: $internalKeys,
                    ancestorCannotEdit: ! $containerCanEdit,
                    ancestorConditional: $containerConditional,
                    properties: $properties,
                    required: $required,
                );

                continue;
            }

            if ($node instanceof FieldContract) {
                $name = $node->getName();
                if ($name === '' || in_array($name, $internalKeys, true)) {
                    continue;
                }

                $fieldSchema = $this->compileField(
                    field: $node,
                    authContext: $authContext,
                    includeSensitive: $includeSensitive,
                    ancestorCannotEdit: $ancestorCannotEdit,
                    ancestorConditional: $ancestorConditional,
                );

                if ($fieldSchema === null) {
                    continue;
                }

                $properties[$name] = $fieldSchema['schema'];

                if ($fieldSchema['unconditionallyRequired'] && ! in_array($name, $required, true)) {
                    $required[] = $name;
                }
            }
        }
    }

    /**
     * @param  list<string>  $segments
     * @param  list<NodeContract>  $children
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $internalKeys
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     */
    private function collectIntoPrefixedGroup(
        array $segments,
        array $children,
        array $authContext,
        bool $includeSensitive,
        array $internalKeys,
        bool $groupCanEdit,
        bool $groupConditional,
        ?string $groupLabel,
        ?string $groupDescription,
        array &$properties,
        array &$required,
    ): void {
        $segment = array_shift($segments);
        if ($segment === null || $segment === '') {
            return;
        }

        $existed = array_key_exists($segment, $properties);
        $existing = $existed
            ? $properties[$segment]
            : [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [],
            ];

        if ($existed && $groupCanEdit) {
            unset($existing['readOnly']);
        }

        /** @var array<string, array<string, mixed>> $childProperties */
        $childProperties = isset($existing['properties']) && is_array($existing['properties'])
            ? $existing['properties']
            : [];

        /** @var list<string> $childRequired */
        $childRequired = isset($existing['required']) && is_array($existing['required'])
            ? array_values(array_filter($existing['required'], 'is_string'))
            : [];

        $localRequired = [];

        if ($segments !== []) {
            $this->collectIntoPrefixedGroup(
                segments: $segments,
                children: $children,
                authContext: $authContext,
                includeSensitive: $includeSensitive,
                internalKeys: $internalKeys,
                groupCanEdit: $groupCanEdit,
                groupConditional: $groupConditional,
                groupLabel: $groupLabel,
                groupDescription: $groupDescription,
                properties: $childProperties,
                required: $localRequired,
            );
        } else {
            if ($groupLabel !== null && $groupLabel !== '' && ! isset($existing['title'])) {
                $existing['title'] = $groupLabel;
            }
            if ($groupDescription !== null && $groupDescription !== '' && ! isset($existing['description'])) {
                $existing['description'] = $groupDescription;
            }
            if (! $existed && ! $groupCanEdit) {
                $existing['readOnly'] = true;
            }

            $this->collectNodes(
                nodes: $children,
                authContext: $authContext,
                includeSensitive: $includeSensitive,
                internalKeys: $internalKeys,
                ancestorCannotEdit: ! $groupCanEdit,
                ancestorConditional: $groupConditional,
                properties: $childProperties,
                required: $localRequired,
            );
        }

        if ($childProperties === [] && ! $existed) {
            return;
        }

        $mergedRequired = array_values(array_unique([...$childRequired, ...$localRequired]));

        $existing['properties'] = $childProperties === [] ? new stdClass : $childProperties;

        if ($mergedRequired !== []) {
            $existing['required'] = $mergedRequired;
        } else {
            unset($existing['required']);
        }

        $properties[$segment] = $existing;

        if ($groupCanEdit && ! $groupConditional && $localRequired !== [] && ! in_array($segment, $required, true)) {
            $required[] = $segment;
        }
    }

    /**
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $internalKeys
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     */
    private function collectRepeater(
        Repeater $repeater,
        array $authContext,
        bool $includeSensitive,
        array $internalKeys,
        bool $ancestorCannotEdit,
        bool $ancestorConditional,
        array &$properties,
        array &$required,
    ): void {
        $name = $repeater->getName();
        if ($name === '' || in_array($name, $internalKeys, true)) {
            return;
        }

        $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($repeater, $authContext);
        $isReadonly = $repeater->isReadonly();
        $isConditional = $ancestorConditional || $this->hasVisibilityCondition($repeater);

        $itemProperties = [];
        $itemRequired = [];

        $this->collectNodes(
            nodes: [...$repeater->getChildren(), ...$repeater->getPivotSchema()],
            authContext: $authContext,
            includeSensitive: $includeSensitive,
            internalKeys: $internalKeys,
            ancestorCannotEdit: ! $canEdit,
            ancestorConditional: false,
            properties: $itemProperties,
            required: $itemRequired,
        );

        $rawRules = $this->readProperty($repeater, 'rules');
        $hasCustomRules = false;
        $explicitRules = [];
        if ($rawRules instanceof Closure) {
            $hasCustomRules = true;
        } elseif (is_array($rawRules)) {
            $explicitRules = array_values($rawRules);
        }

        $mapped = $this->ruleMapper->map($explicitRules, 'array');
        $hasCustomRules = $hasCustomRules || $mapped['hasCustomRules'];

        $minItems = $repeater->getMinItems();
        $mappedMin = isset($mapped['schema']['minItems']) && is_int($mapped['schema']['minItems'])
            ? $mapped['schema']['minItems']
            : null;
        if ($mappedMin !== null) {
            $minItems = $minItems !== null ? max($minItems, $mappedMin) : $mappedMin;
        }

        $maxItems = $repeater->getMaxItems();
        $mappedMax = isset($mapped['schema']['maxItems']) && is_int($mapped['schema']['maxItems'])
            ? $mapped['schema']['maxItems']
            : null;
        if ($mappedMax !== null) {
            $maxItems = $maxItems !== null ? min($maxItems, $mappedMax) : $mappedMax;
        }

        $isUnconditionallyRequired = $canEdit && ! $isReadonly && ! $isConditional && (
            $mapped['required']
            || (
                $minItems !== null
                && $minItems > 0
                && ! $mapped['nullable']
                && ! $mapped['conditionallyRequired']
                && ! $this->hasRuleNamed($explicitRules, ['sometimes', 'present'])
            )
        );

        $itemSchema = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $itemProperties === [] ? new stdClass : $itemProperties,
        ];
        if ($itemRequired !== []) {
            $itemSchema['required'] = array_values(array_unique($itemRequired));
        }

        $schema = $mapped['schema'];
        $schema['type'] = ($mapped['nullable'] && ! $isUnconditionallyRequired)
            ? ['array', 'null']
            : 'array';

        $label = $repeater->getLabel();
        if ($label !== null && $label !== '') {
            $schema['title'] = $label;
        }

        $description = $repeater->getDescription();
        if ($description !== null && $description !== '') {
            $schema['description'] = $description;
        }

        if ($minItems !== null) {
            $schema['minItems'] = $minItems;
        }

        if ($maxItems !== null) {
            $schema['maxItems'] = $maxItems;
        }

        if (! $canEdit || $isReadonly) {
            $schema['readOnly'] = true;
        }

        if ($hasCustomRules) {
            $schema['x-custom-rules'] = true;
        }

        $schema['items'] = $itemSchema;

        $properties[$name] = $schema;

        if ($isUnconditionallyRequired && ! in_array($name, $required, true)) {
            $required[] = $name;
        }
    }

    /**
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $internalKeys
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     */
    private function collectBlockBuilder(
        BlockBuilder $blockBuilder,
        array $authContext,
        bool $includeSensitive,
        array $internalKeys,
        bool $ancestorCannotEdit,
        bool $ancestorConditional,
        array &$properties,
        array &$required,
    ): void {
        $name = $blockBuilder->getName();
        if ($name === '' || in_array($name, $internalKeys, true)) {
            return;
        }

        $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($blockBuilder, $authContext);
        $isReadonly = $blockBuilder->isReadonly();
        $isConditional = $ancestorConditional || $this->hasVisibilityCondition($blockBuilder);
        $typeKey = $blockBuilder->getTypeKey();
        $dataKey = $blockBuilder->getDataKey();

        $oneOf = [];
        foreach ($blockBuilder->getBlocks() as $block) {
            if (! $block->canBeSeen($authContext)) {
                continue;
            }

            $blockProperties = [];
            $blockRequired = [];

            $this->collectNodes(
                nodes: $block->getSchema(),
                authContext: $authContext,
                includeSensitive: $includeSensitive,
                internalKeys: $internalKeys,
                ancestorCannotEdit: ! $canEdit,
                ancestorConditional: false,
                properties: $blockProperties,
                required: $blockRequired,
            );

            $dataSchema = [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => $blockProperties === [] ? new stdClass : $blockProperties,
            ];
            if ($blockRequired !== []) {
                $dataSchema['required'] = array_values(array_unique($blockRequired));
            }

            $branchSchema = [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    $typeKey => ['const' => $block->getType()],
                    $dataKey => $dataSchema,
                ],
                'required' => [$typeKey, $dataKey],
            ];

            $blockLabel = $block->getLabel();
            if ($blockLabel !== '') {
                $branchSchema['title'] = $blockLabel;
            }

            $blockDescription = $block->getDescription();
            if ($blockDescription !== null && $blockDescription !== '') {
                $branchSchema['description'] = $blockDescription;
            }

            $oneOf[] = $branchSchema;
        }

        $rawRules = $this->readProperty($blockBuilder, 'rules');
        $hasCustomRules = false;
        $explicitRules = [];
        if ($rawRules instanceof Closure) {
            $hasCustomRules = true;
        } elseif (is_array($rawRules)) {
            $explicitRules = array_values($rawRules);
        }

        $mapped = $this->ruleMapper->map($explicitRules, 'array');
        $hasCustomRules = $hasCustomRules || $mapped['hasCustomRules'];

        $minItems = $blockBuilder->getMinItems();
        $mappedMin = isset($mapped['schema']['minItems']) && is_int($mapped['schema']['minItems'])
            ? $mapped['schema']['minItems']
            : null;
        if ($mappedMin !== null) {
            $minItems = $minItems !== null ? max($minItems, $mappedMin) : $mappedMin;
        }

        $maxItems = $blockBuilder->getMaxItems();
        $mappedMax = isset($mapped['schema']['maxItems']) && is_int($mapped['schema']['maxItems'])
            ? $mapped['schema']['maxItems']
            : null;
        if ($mappedMax !== null) {
            $maxItems = $maxItems !== null ? min($maxItems, $mappedMax) : $mappedMax;
        }

        $isUnconditionallyRequired = $canEdit && ! $isReadonly && ! $isConditional && (
            $mapped['required']
            || (
                $minItems !== null
                && $minItems > 0
                && ! $mapped['nullable']
                && ! $mapped['conditionallyRequired']
                && ! $this->hasRuleNamed($explicitRules, ['sometimes', 'present'])
            )
        );

        $schema = $mapped['schema'];
        $schema['type'] = ($mapped['nullable'] && ! $isUnconditionallyRequired)
            ? ['array', 'null']
            : 'array';

        $label = $blockBuilder->getLabel();
        if ($label !== null && $label !== '') {
            $schema['title'] = $label;
        }

        $description = $blockBuilder->getDescription();
        if ($description !== null && $description !== '') {
            $schema['description'] = $description;
        }

        if ($minItems !== null) {
            $schema['minItems'] = $minItems;
        }

        if ($maxItems !== null) {
            $schema['maxItems'] = $maxItems;
        }

        if (! $canEdit || $isReadonly) {
            $schema['readOnly'] = true;
        }

        if ($hasCustomRules) {
            $schema['x-custom-rules'] = true;
        }

        if ($oneOf !== []) {
            $schema['items'] = ['oneOf' => $oneOf];
        } else {
            $schema['maxItems'] = 0;
            $schema['items'] = false;
        }

        $properties[$name] = $schema;

        if ($isUnconditionallyRequired && ! in_array($name, $required, true)) {
            $required[] = $name;
        }
    }

    /**
     * @param  array<string, mixed>  $authContext
     * @return array{schema: array<string, mixed>, unconditionallyRequired: bool}|null
     */
    private function compileField(
        FieldContract $field,
        array $authContext,
        bool $includeSensitive,
        bool $ancestorCannotEdit,
        bool $ancestorConditional,
    ): ?array {
        $isSensitive = $field->isRedacted() || $field->isEncrypted() || $field->isSensitive();
        if ($isSensitive && ! $includeSensitive) {
            return null;
        }

        $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($field, $authContext);
        $isReadonly = $field instanceof AbstractField && $field->isReadonly();
        $isConditional = $ancestorConditional || $this->hasVisibilityCondition($field);
        $isExplicitlyRequired = $this->readProperty($field, 'required') === true;
        $hasRequiredCondition = $this->hasRequiredCondition($field);

        $rawRules = $field->getRules([]);
        $rulesForMapper = $this->filterAutoGeneratedRules($field, $rawRules);
        $expectedType = $this->expectedTypeForField($field);
        $mapped = $this->ruleMapper->map($rulesForMapper, $expectedType);

        $isRequired = $isExplicitlyRequired || $mapped['required'];
        $unconditionallyRequired = $canEdit && ! $isReadonly && ! $isConditional && $isRequired;
        $hasCustomRules = $mapped['hasCustomRules'];

        $schema = $this->buildFieldTypeSchema($field, $mapped['schema'], $authContext, $includeSensitive);

        $nullable = $this->shouldBeNullable(
            field: $field,
            mappedNullable: $mapped['nullable'],
            isRequired: $isRequired,
            hasRequiredCondition: $hasRequiredCondition || $mapped['conditionallyRequired'],
            rawRules: $rawRules,
        );

        if ($nullable) {
            $schema = $this->applyNullability($schema);
        }

        $schema = $this->applyFieldMetadata(
            field: $field,
            schema: $schema,
            isSensitive: $isSensitive,
            canEdit: $canEdit,
            hasCustomRules: $hasCustomRules,
        );

        return [
            'schema' => $schema,
            'unconditionallyRequired' => $unconditionallyRequired,
        ];
    }

    /**
     * @param  list<mixed>  $rules
     * @return list<mixed>
     */
    private function filterAutoGeneratedRules(FieldContract $field, array $rules): array
    {
        if ($field instanceof DateRangePicker) {
            return array_values(array_filter(
                $rules,
                static fn (mixed $rule): bool => $rule !== 'array',
            ));
        }

        if ($field instanceof DatePicker) {
            $minDate = $this->readStringProperty($field, 'minDate');
            $maxDate = $this->readStringProperty($field, 'maxDate');
            $skip = [];
            if ($minDate !== null) {
                $skip[] = "after_or_equal:{$minDate}";
            }
            if ($maxDate !== null) {
                $skip[] = "before_or_equal:{$maxDate}";
            }

            if ($field->getFormat() !== 'Y-m-d') {
                $skip[] = 'date';
            }

            return $skip === []
                ? $rules
                : array_values(array_filter(
                    $rules,
                    static fn (mixed $rule): bool => ! is_string($rule) || ! in_array($rule, $skip, true),
                ));
        }

        if ($field instanceof DateTimePicker) {
            $minDateTime = $this->readStringProperty($field, 'minDateTime');
            $maxDateTime = $this->readStringProperty($field, 'maxDateTime');
            $skip = ['date'];
            if ($minDateTime !== null) {
                $skip[] = "after_or_equal:{$minDateTime}";
            }
            if ($maxDateTime !== null) {
                $skip[] = "before_or_equal:{$maxDateTime}";
            }

            return array_values(array_filter(
                $rules,
                static fn (mixed $rule): bool => ! is_string($rule) || ! in_array($rule, $skip, true),
            ));
        }

        return $rules;
    }

    private function expectedTypeForField(FieldContract $field): ?string
    {
        return match (true) {
            $field instanceof TextInput,
            $field instanceof PasswordInput,
            $field instanceof Textarea,
            $field instanceof DatePicker,
            $field instanceof TimePicker,
            $field instanceof DateTimePicker => 'string',
            $field instanceof NumberInput => $this->readProperty($field, 'integer') === true ? 'integer' : 'number',
            $field instanceof CurrencyInput => 'number',
            $field instanceof DateRangePicker => 'object',
            $field instanceof MultiSelect,
            $field instanceof CheckboxGroup,
            $field instanceof TagInput => 'array',
            $field instanceof Combobox => $field->isMultiple() ? 'array' : null,
            $field instanceof FileUpload => $field->isMultiple() ? 'array' : null,
            $field instanceof Toggle => 'boolean',
            $field instanceof Checkbox => $this->isBooleanCheckbox($field) ? 'boolean' : null,
            $field instanceof HiddenInput => $this->hiddenExpectedType($field),
            default => null,
        };
    }

    private function hiddenExpectedType(HiddenInput $field): string
    {
        foreach ($field->getRules([]) as $rule) {
            if (! is_string($rule)) {
                continue;
            }

            $name = strtolower(trim(explode(':', $rule, 2)[0]));
            if (in_array($name, ['integer', 'int'], true)) {
                return 'integer';
            }
            if ($name === 'numeric') {
                return 'number';
            }
            if (in_array($name, ['boolean', 'bool'], true)) {
                return 'boolean';
            }
            if (in_array($name, ['array', 'list'], true)) {
                return 'array';
            }
        }

        return 'string';
    }

    /**
     * @param  array<string, mixed>  $mappedSchema
     * @param  array<string, mixed>  $authContext
     * @return array<string, mixed>
     */
    private function buildFieldTypeSchema(
        FieldContract $field,
        array $mappedSchema,
        array $authContext = [],
        bool $includeSensitive = false,
    ): array {
        if ($field instanceof MatrixField) {
            $customSchema = $field->toJsonSchemaPropertyForContext($authContext, $includeSensitive);
            if (array_key_exists('type', $customSchema)) {
                unset($mappedSchema['type']);
            }

            return [...$mappedSchema, ...$customSchema];
        }

        if ($field instanceof ProvidesJsonSchema) {
            $customSchema = $field->toJsonSchemaProperty();
            if (
                array_key_exists('type', $customSchema)
                || array_key_exists('oneOf', $customSchema)
                || array_key_exists('anyOf', $customSchema)
                || array_key_exists('const', $customSchema)
                || array_key_exists('enum', $customSchema)
            ) {
                unset($mappedSchema['type']);
            }

            return [...$mappedSchema, ...$customSchema];
        }

        if ($field instanceof TextInput) {
            $schema = $mappedSchema;
            $schema['type'] = 'string';
            $inputType = $this->readStringProperty($field, 'type');
            if ($inputType === 'email') {
                $schema['format'] = 'email';
            } elseif ($inputType === 'url') {
                $schema['format'] = 'uri';
            }

            return $schema;
        }

        if ($field instanceof PasswordInput) {
            $schema = $mappedSchema;
            $schema['type'] = 'string';
            $schema['format'] = 'password';

            return $schema;
        }

        if ($field instanceof Textarea) {
            $schema = $mappedSchema;
            $schema['type'] = 'string';

            return $schema;
        }

        if ($field instanceof NumberInput) {
            $schema = $mappedSchema;
            $step = $this->readProperty($field, 'step');
            if (! isset($schema['multipleOf']) && is_numeric($step)) {
                $numericStep = is_int($step) || is_float($step)
                    ? $step
                    : (str_contains((string) $step, '.') ? (float) $step : (int) $step);
                if ($numericStep > 0) {
                    $schema['multipleOf'] = $numericStep;
                }
            }

            return $schema;
        }

        if ($field instanceof CurrencyInput) {
            $schema = $mappedSchema;
            $schema['type'] = 'number';
            $schema['x-currency'] = $field->getCurrency();
            $precision = $this->readProperty($field, 'precision');
            $schema['x-precision'] = is_int($precision) ? $precision : 2;

            return $schema;
        }

        if ($field instanceof HiddenInput) {
            return $mappedSchema;
        }

        if ($field instanceof Select || $field instanceof RadioGroup || $field instanceof SegmentedControl) {
            return $this->buildSingleOptionSchema($field, $mappedSchema);
        }

        if ($field instanceof Combobox) {
            return $this->buildComboboxSchema($field, $mappedSchema);
        }

        if ($field instanceof MultiSelect || $field instanceof CheckboxGroup) {
            return $this->buildMultiOptionSchema($field, $mappedSchema);
        }

        if ($field instanceof TagInput) {
            $schema = $mappedSchema;
            $schema['type'] = 'array';
            $schema['items'] = ['type' => 'string'];

            return $schema;
        }

        if ($field instanceof Checkbox) {
            return $this->buildCheckboxSchema($field, $mappedSchema);
        }

        if ($field instanceof Toggle) {
            $schema = $mappedSchema;
            $schema['type'] = 'boolean';

            return $schema;
        }

        if ($field instanceof DatePicker) {
            $schema = $mappedSchema;
            $schema['type'] = 'string';
            if ($field->getFormat() === 'Y-m-d' && ! isset($schema['format'])) {
                $schema['format'] = 'date';
            }
            $minDate = $this->readStringProperty($field, 'minDate');
            $maxDate = $this->readStringProperty($field, 'maxDate');
            if ($minDate !== null) {
                $schema['x-min-date'] = $minDate;
            }
            if ($maxDate !== null) {
                $schema['x-max-date'] = $maxDate;
            }

            return $schema;
        }

        if ($field instanceof TimePicker) {
            $schema = $mappedSchema;
            $schema['type'] = 'string';
            $format = $this->readStringProperty($field, 'format') ?? 'H:i';
            if ($format === 'H:i:s') {
                $schema['format'] = 'time';
            } elseif ($format === 'H:i' && ! isset($schema['pattern'])) {
                $schema['pattern'] = '^\d{2}:\d{2}$';
            }

            return $schema;
        }

        if ($field instanceof DateTimePicker) {
            $schema = $mappedSchema;
            $schema['type'] = 'string';
            $schema['format'] = 'date-time';

            return $schema;
        }

        if ($field instanceof DateRangePicker) {
            $schema = $mappedSchema;
            $dateSchema = $field->getFormat() === 'Y-m-d'
                ? ['type' => 'string', 'format' => 'date']
                : ['type' => 'string'];

            $schema['type'] = 'object';
            $schema['additionalProperties'] = false;
            $schema['properties'] = [
                'start' => $dateSchema,
                'end' => $dateSchema,
            ];
            $schema['required'] = ['start', 'end'];

            $mappedKeys = $field->getMappedKeys();
            if ($mappedKeys !== null) {
                $schema['x-mapped-keys'] = $mappedKeys;
            }

            return $schema;
        }

        if ($field instanceof FileUpload) {
            return $this->buildUploadSchema($field, $mappedSchema);
        }

        if ($mappedSchema === []) {
            return [];
        }

        return $mappedSchema;
    }

    /**
     * @param  array<string, mixed>  $mappedSchema
     * @return array<string, mixed>
     */
    private function buildSingleOptionSchema(AbstractOptionField $field, array $mappedSchema): array
    {
        $schema = $mappedSchema;
        $sentinel = $field->getAllowOther()['sentinel'] ?? null;

        if ($field->getOptionProvider() !== null) {
            unset($schema['enum']);
            $optionSchema = ['type' => ['string', 'integer']];
            $schema['x-remote-options'] = true;
        } else {
            $values = $this->extractOptionValues($field);
            if ($values !== []) {
                $optionSchema = [
                    'type' => $this->inferOptionScalarType($values),
                    'enum' => $values,
                ];
            } else {
                $optionSchema = ['type' => $schema['type'] ?? ['string', 'integer']];
            }
        }

        if ($sentinel !== null) {
            unset($schema['type'], $schema['enum']);

            return [...$schema, ...$this->wrapWithAllowOther($optionSchema, $sentinel)];
        }

        return [...$schema, ...$optionSchema];
    }

    /**
     * @param  array<string, mixed>  $mappedSchema
     * @return array<string, mixed>
     */
    private function buildComboboxSchema(Combobox $field, array $mappedSchema): array
    {
        $schema = $mappedSchema;
        $isRemote = $field->getOptionProvider() !== null;
        $values = $isRemote ? [] : $this->extractOptionValues($field);
        $sentinel = $field->getAllowOther()['sentinel'] ?? null;

        if ($field->isMultiple()) {
            $schema['type'] = 'array';
            if ($isRemote) {
                $itemSchema = ['type' => ['string', 'integer']];
                $schema['x-remote-options'] = true;
            } elseif ($values !== [] && ! $field->allowsCustom()) {
                $itemSchema = [
                    'type' => $this->inferOptionScalarType($values),
                    'enum' => $values,
                ];
            } else {
                $itemType = $values !== []
                    ? $this->inferOptionScalarType($values)
                    : ['string', 'integer'];
                $itemSchema = [
                    'type' => $field->allowsCustom() ? $this->includeStringType($itemType) : $itemType,
                ];
            }

            $schema['items'] = $sentinel !== null
                ? $this->wrapWithAllowOther($itemSchema, $sentinel)
                : $itemSchema;

            return $schema;
        }

        if ($isRemote) {
            unset($schema['enum']);
            $optionSchema = ['type' => ['string', 'integer']];
            $schema['x-remote-options'] = true;
        } elseif ($values !== []) {
            $scalarType = $this->inferOptionScalarType($values);
            if ($field->allowsCustom()) {
                unset($schema['enum']);
                $optionSchema = ['type' => $this->includeStringType($scalarType)];
            } else {
                $optionSchema = [
                    'type' => $scalarType,
                    'enum' => $values,
                ];
            }
        } else {
            $optionSchema = ['type' => $schema['type'] ?? 'string'];
        }

        if ($sentinel !== null) {
            unset($schema['type'], $schema['enum']);

            return [...$schema, ...$this->wrapWithAllowOther($optionSchema, $sentinel)];
        }

        return [...$schema, ...$optionSchema];
    }

    /**
     * @param  array<string, mixed>  $mappedSchema
     * @return array<string, mixed>
     */
    private function buildMultiOptionSchema(AbstractOptionField $field, array $mappedSchema): array
    {
        $schema = $mappedSchema;
        $schema['type'] = 'array';
        $schema['uniqueItems'] = true;
        $sentinel = $field->getAllowOther()['sentinel'] ?? null;

        if ($field->getOptionProvider() !== null) {
            $itemSchema = ['type' => ['string', 'integer']];
            $schema['x-remote-options'] = true;
        } else {
            $values = $this->extractOptionValues($field);
            $itemSchema = $values !== []
                ? [
                    'type' => $this->inferOptionScalarType($values),
                    'enum' => $values,
                ]
                : ['type' => ['string', 'integer']];
        }

        $schema['items'] = $sentinel !== null
            ? $this->wrapWithAllowOther($itemSchema, $sentinel)
            : $itemSchema;

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $optionSchema
     * @return array{oneOf: list<array<string, mixed>>}
     */
    private function wrapWithAllowOther(array $optionSchema, string $sentinel): array
    {
        $enum = $optionSchema['enum'] ?? null;
        if (! is_array($enum) || in_array($sentinel, $enum, true)) {
            $optionSchema['not'] = ['const' => $sentinel];
        }

        return [
            'oneOf' => [
                $optionSchema,
                ['const' => $sentinel],
                [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['value'],
                    'properties' => [
                        'value' => ['const' => $sentinel],
                        'other' => ['type' => 'string'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $mappedSchema
     * @return array<string, mixed>
     */
    private function buildCheckboxSchema(Checkbox $field, array $mappedSchema): array
    {
        $schema = $mappedSchema;
        $checked = $this->readProperty($field, 'checkedValue');
        $unchecked = $this->readProperty($field, 'uncheckedValue');

        if ($this->isBooleanCheckbox($field)) {
            $schema['type'] = 'boolean';

            return $schema;
        }

        $values = [];
        foreach ([$checked, $unchecked] as $candidate) {
            if (! in_array($candidate, $values, true)) {
                $values[] = $candidate;
            }
        }
        $types = [];
        foreach ($values as $value) {
            $type = match (true) {
                is_bool($value) => 'boolean',
                is_int($value) => 'integer',
                is_float($value) => 'number',
                is_string($value) => 'string',
                $value === null => 'null',
                default => null,
            };

            if ($type !== null && ! in_array($type, $types, true)) {
                $types[] = $type;
            }
        }

        if ($types !== []) {
            $schema['type'] = count($types) === 1 ? $types[0] : $types;
        }
        $schema['enum'] = $values;

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $mappedSchema
     * @return array<string, mixed>
     */
    private function buildUploadSchema(FileUpload $field, array $mappedSchema): array
    {
        $schema = $mappedSchema;

        $itemSchema = $field->getUploadMode() === 'direct'
            ? [
                'type' => 'string',
                'contentEncoding' => 'binary',
            ]
            : [
                'oneOf' => [
                    [
                        'type' => 'string',
                        'pattern' => self::TEMP_UPLOAD_TOKEN_PATTERN,
                    ],
                    [
                        'type' => 'object',
                        'properties' => [
                            'token' => [
                                'type' => 'string',
                                'pattern' => self::TEMP_UPLOAD_TOKEN_PATTERN,
                            ],
                            'name' => ['type' => 'string'],
                            'size' => ['type' => 'integer', 'minimum' => 0],
                            'mime' => ['type' => 'string'],
                        ],
                        'required' => ['token'],
                    ],
                ],
            ];

        if ($field->isMultiple()) {
            $schema['type'] = 'array';
            $schema['items'] = $itemSchema;

            return $schema;
        }

        if ($field->getUploadMode() !== 'direct') {
            unset($schema['type']);
        }

        return [...$schema, ...$itemSchema];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function applyFieldMetadata(
        FieldContract $field,
        array $schema,
        bool $isSensitive,
        bool $canEdit,
        bool $hasCustomRules,
    ): array {
        $isReadonly = false;

        if ($field instanceof AbstractField) {
            $label = $this->resolveFieldText($field, $field->getLabel());
            if ($label !== null && $label !== '') {
                $schema['title'] = $label;
            }

            $hint = $this->resolveFieldText($field, $field->getHint());
            if ($hint !== null && $hint !== '') {
                $schema['description'] = $hint;
            }

            if ($field->getDeprecated() !== null) {
                $schema['deprecated'] = true;
            }

            if (! $isSensitive && $field->hasDefault()) {
                $defaultValue = $field->getDefault();
                if (! $defaultValue instanceof Closure) {
                    $normalizedDefault = $this->normalizeDefaultValue($defaultValue);
                    if ($normalizedDefault['exportable']) {
                        $schema['default'] = $normalizedDefault['value'];
                    }
                }
            }

            $isReadonly = $field->isReadonly();
        }

        if (! $canEdit || $isReadonly) {
            $schema['readOnly'] = true;
        }

        if ($isSensitive) {
            $schema['writeOnly'] = true;
            unset($schema['default'], $schema['examples']);
        }

        if ($hasCustomRules) {
            $schema['x-custom-rules'] = true;
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function applyNullability(array $schema): array
    {
        if (isset($schema['oneOf']) && is_array($schema['oneOf'])) {
            $hasNullBranch = false;
            foreach ($schema['oneOf'] as $branch) {
                if (is_array($branch) && ($branch['type'] ?? null) === 'null') {
                    $hasNullBranch = true;

                    break;
                }
            }

            if (! $hasNullBranch) {
                $schema['oneOf'][] = ['type' => 'null'];
            }

            return $schema;
        }

        if (isset($schema['type'])) {
            if (is_string($schema['type'])) {
                if ($schema['type'] !== 'null') {
                    $schema['type'] = [$schema['type'], 'null'];
                }
            } elseif (is_array($schema['type']) && ! in_array('null', $schema['type'], true)) {
                $schema['type'][] = 'null';
            }
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array(null, $schema['enum'], true)) {
            $schema['enum'][] = null;
        }

        return $schema;
    }

    /**
     * @param  list<mixed>  $rawRules
     */
    private function shouldBeNullable(
        FieldContract $field,
        bool $mappedNullable,
        bool $isRequired,
        bool $hasRequiredCondition,
        array $rawRules,
    ): bool {
        if ($isRequired) {
            return false;
        }

        if ($mappedNullable) {
            return true;
        }

        if ($this->hasRuleNamed($rawRules, ['filled', 'accepted', 'declined'])) {
            return false;
        }

        if ($hasRequiredCondition) {
            return true;
        }

        return $field instanceof TimePicker
            || $field instanceof HiddenInput
            || ($field instanceof FileUpload && ! $field->isMultiple())
            || $field instanceof Select
            || $field instanceof RadioGroup
            || $field instanceof SegmentedControl
            || ($field instanceof Combobox && ! $field->isMultiple());
    }

    /**
     * @return list<string|int>
     */
    private function extractOptionValues(AbstractOptionField $field): array
    {
        $options = $field->getOptions();
        if ($options !== []) {
            $values = [];
            foreach ($options as $item) {
                if (! in_array($item->value, $values, true)) {
                    $values[] = $item->value;
                }
            }

            return $values;
        }

        $cast = $field->getCast();
        if ($cast instanceof EnumCast) {
            $enumClass = $cast->enumClass;
            $values = [];
            foreach ($enumClass::cases() as $case) {
                if (! in_array($case->value, $values, true)) {
                    $values[] = $case->value;
                }
            }

            return $values;
        }

        return [];
    }

    /**
     * @param  list<string|int>  $values
     * @return string|list<string>
     */
    private function inferOptionScalarType(array $values): string|array
    {
        $types = [];
        foreach ($values as $value) {
            $type = is_int($value) ? 'integer' : 'string';
            if (! in_array($type, $types, true)) {
                $types[] = $type;
            }
        }

        return count($types) === 1 ? $types[0] : $types;
    }

    /**
     * @param  string|list<string>  $type
     * @return string|list<string>
     */
    private function includeStringType(string|array $type): string|array
    {
        if ($type === 'string') {
            return 'string';
        }

        if (is_string($type)) {
            return ['string', $type];
        }

        return in_array('string', $type, true) ? $type : ['string', ...$type];
    }

    private function isBooleanCheckbox(Checkbox $field): bool
    {
        $checked = $this->readProperty($field, 'checkedValue');
        $unchecked = $this->readProperty($field, 'uncheckedValue');

        return ($checked === true && $unchecked === false)
            || ($checked === false && $unchecked === true);
    }

    /**
     * @return array{exportable: bool, value: mixed}
     */
    private function normalizeDefaultValue(mixed $value): array
    {
        if ($value === null || is_scalar($value)) {
            return ['exportable' => true, 'value' => $value];
        }

        if ($value instanceof BackedEnum) {
            return ['exportable' => true, 'value' => $value->value];
        }

        if ($value instanceof DateTimeInterface) {
            return ['exportable' => true, 'value' => $value->format(DateTimeInterface::ATOM)];
        }

        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $item) {
                $converted = $this->normalizeDefaultValue($item);
                if (! $converted['exportable']) {
                    return ['exportable' => false, 'value' => null];
                }
                $normalized[$key] = $converted['value'];
            }

            return ['exportable' => true, 'value' => $normalized];
        }

        return ['exportable' => false, 'value' => null];
    }

    private function resolveFieldText(FieldContract $field, ?string $value): ?string
    {
        if ($value === null || $value === '' || ! $field instanceof AbstractField || ! $field->shouldTranslateLabel()) {
            return $value;
        }

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('translator')) {
            return $value;
        }

        $translator = $container->make('translator');

        $translated = $translator->get($value, [], $field->getLocale());

        return is_string($translated) ? $translated : $value;
    }

    private function resolveFormTitle(AbstractForm $form): string
    {
        $reflection = new ReflectionClass($form);
        if (! $reflection->isAnonymous()) {
            return $reflection->getShortName();
        }

        return $this->studlyFormId($form);
    }

    private function studlyFormId(AbstractForm $form): string
    {
        $normalized = str_replace(['-', '_', '.'], ' ', $form->id());
        $studly = Str::studly($normalized);

        if ($studly === '') {
            return 'Form';
        }

        return preg_match('/^[0-9]/', $studly) === 1 ? "Form{$studly}" : $studly;
    }

    private function normalizeOpenApiPath(string $endpointUrl): string
    {
        if (str_starts_with($endpointUrl, 'http://') || str_starts_with($endpointUrl, 'https://')) {
            $parsedPath = parse_url($endpointUrl, PHP_URL_PATH);

            return is_string($parsedPath) && $parsedPath !== ''
                ? (str_starts_with($parsedPath, '/') ? $parsedPath : "/{$parsedPath}")
                : '/';
        }

        return str_starts_with($endpointUrl, '/') ? $endpointUrl : "/{$endpointUrl}";
    }

    /**
     * @param  list<string>  $segments
     * @param  list<string>  $internalKeys
     */
    private function containsInternalKey(array $segments, array $internalKeys): bool
    {
        foreach ($segments as $segment) {
            if (in_array($segment, $internalKeys, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<mixed>  $rules
     * @param  list<string>  $names
     */
    private function hasRuleNamed(array $rules, array $names): bool
    {
        foreach ($rules as $rule) {
            if (! is_string($rule)) {
                continue;
            }

            $ruleName = strtolower(trim(explode(':', $rule, 2)[0]));
            if (in_array($ruleName, $names, true)) {
                return true;
            }
        }

        return false;
    }

    private function hasVisibilityCondition(NodeContract $node): bool
    {
        $visible = $this->readProperty($node, 'visibleCondition');
        if ($visible !== null && $visible !== true) {
            return true;
        }

        $hidden = $this->readProperty($node, 'hiddenCondition');

        return $hidden !== null && $hidden !== false;
    }

    private function hasRequiredCondition(FieldContract $field): bool
    {
        $requiredCondition = $this->readProperty($field, 'requiredCondition');

        return $requiredCondition !== null && $requiredCondition !== false;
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

    private function readStringProperty(object $target, string $property): ?string
    {
        $value = $this->readProperty($target, $property);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function readProperty(object $target, string $property): mixed
    {
        $reflection = new ReflectionClass($target);
        while ($reflection !== false) {
            if ($reflection->hasProperty($property)) {
                return $reflection->getProperty($property)->getValue($target);
            }

            $reflection = $reflection->getParentClass();
        }

        return null;
    }
}
