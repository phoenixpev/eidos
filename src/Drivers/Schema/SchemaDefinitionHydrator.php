<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Schema;

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\BlockContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Enums\DependencyBehavior;
use Eidos\Forms\Enums\LabelPosition;
use Eidos\Forms\Enums\OptionTemplate;
use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Exceptions\InvalidSchemaDefinitionException;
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
use Eidos\Forms\Fields\ImageUpload;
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
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Columns;
use Eidos\Forms\Layouts\Fieldset;
use Eidos\Forms\Layouts\Flex;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Layouts\Tab;
use Eidos\Forms\Layouts\TableRepeater;
use Eidos\Forms\Layouts\Tabs;
use InvalidArgumentException;
use ReflectionClass;
use ValueError;

final class SchemaDefinitionHydrator
{
    public const MAX_DEPTH = 12;

    public const MAX_NODES = 500;

    private const MAX_CONDITION_DEPTH = 16;

    private const MAX_CONDITION_NODES = 256;

    private const MAX_KEY_SCAN_DEPTH = 32;

    private const MAX_KEY_SCAN_NODES = 5000;

    private const MAX_REGEX_LENGTH = 256;

    /** @var list<string> */
    private const BLOCKED_RULES = [
        'exists',
        'unique',
        'active_url',
        'password',
        'current_password',
    ];

    /** @var list<string> */
    private const ALLOWED_RULES = [
        'accepted',
        'accepted_if',
        'after',
        'after_or_equal',
        'alpha',
        'alpha_dash',
        'alpha_num',
        'array',
        'ascii',
        'bail',
        'before',
        'before_or_equal',
        'between',
        'boolean',
        'confirmed',
        'date',
        'date_equals',
        'date_format',
        'decimal',
        'declined',
        'declined_if',
        'different',
        'digits',
        'digits_between',
        'dimensions',
        'distinct',
        'doesnt_end_with',
        'doesnt_start_with',
        'email',
        'ends_with',
        'enum',
        'exclude',
        'exclude_if',
        'exclude_unless',
        'exclude_with',
        'exclude_without',
        'extensions',
        'file',
        'filled',
        'gt',
        'gte',
        'hex_color',
        'image',
        'in',
        'in_array',
        'in_array_keys',
        'integer',
        'ip',
        'ipv4',
        'ipv6',
        'json',
        'list',
        'lowercase',
        'lt',
        'lte',
        'mac_address',
        'max',
        'max_digits',
        'mimes',
        'mimetypes',
        'min',
        'min_digits',
        'missing',
        'missing_if',
        'missing_unless',
        'missing_with',
        'missing_with_all',
        'multiple_of',
        'not_in',
        'not_regex',
        'nullable',
        'numeric',
        'present',
        'present_if',
        'present_unless',
        'present_with',
        'present_with_all',
        'prohibited',
        'prohibited_if',
        'prohibited_if_accepted',
        'prohibited_if_declined',
        'prohibited_unless',
        'prohibits',
        'regex',
        'required',
        'required_array_keys',
        'required_if',
        'required_if_accepted',
        'required_if_declined',
        'required_unless',
        'required_with',
        'required_with_all',
        'required_without',
        'required_without_all',
        'same',
        'size',
        'sometimes',
        'starts_with',
        'string',
        'timezone',
        'ulid',
        'uppercase',
        'url',
        'uuid',
    ];

    /** @var array<string, class-string<NodeContract>> */
    private const BUILTIN_FIELDS = [
        'text' => TextInput::class,
        'textarea' => Textarea::class,
        'number' => NumberInput::class,
        'currency' => CurrencyInput::class,
        'password' => PasswordInput::class,
        'hidden' => HiddenInput::class,
        'checkbox' => Checkbox::class,
        'checkbox-group' => CheckboxGroup::class,
        'toggle' => Toggle::class,
        'radio-group' => RadioGroup::class,
        'segmented-control' => SegmentedControl::class,
        'select' => Select::class,
        'multi-select' => MultiSelect::class,
        'combobox' => Combobox::class,
        'tag-input' => TagInput::class,
        'date' => DatePicker::class,
        'datetime' => DateTimePicker::class,
        'date-range' => DateRangePicker::class,
        'time' => TimePicker::class,
        'file' => FileUpload::class,
        'image' => ImageUpload::class,
    ];

    /** @var array<string, class-string<AbstractContainer>> */
    private const BUILTIN_LAYOUTS = [
        'section' => Section::class,
        'fieldset' => Fieldset::class,
        'grid' => Grid::class,
        'columns' => Columns::class,
        'flex' => Flex::class,
        'group' => Group::class,
        'repeater' => Repeater::class,
        'table_repeater' => TableRepeater::class,
        'tabs' => Tabs::class,
        'tab' => Tab::class,
        'step' => Step::class,
        'block_builder' => BlockBuilder::class,
    ];

    /** @var list<string> */
    private const FORBIDDEN_KEYS = [
        '__construct',
        '__destruct',
        '__call',
        '__callstatic',
        '__get',
        '__set',
        '__clone',
        '__wakeup',
        '__unserialize',
        '__serialize',
        '__tostring',
        '__invoke',
        '__proto__',
        'constructor',
        'prototype',
    ];

    /** @var list<string> */
    private const ALLOWED_BREAKPOINTS = ['default', 'sm', 'md', 'lg', 'xl'];

    /** @var list<string> */
    private const ALLOWED_TEXT_TYPES = ['text', 'email', 'url', 'tel', 'search'];

    /** @var list<string> */
    private const ALLOWED_META_KEYS = ['nodeType', 'component', 'name', 'children', 'blocks', 'props', 'pivotSchema'];

    /** @var list<string> */
    private const ALLOWED_COMMON_SETTERS = [
        'label',
        'description',
        'hint',
        'placeholder',
        'tooltip',
        'prefix',
        'suffix',
        'icon',
        'path',
        'default',
        'required',
        'disabled',
        'readonly',
        'dehydrated',
        'columnSpan',
        'columnStart',
        'labelPosition',
        'wrapperClass',
        'inputClass',
        'copyable',
        'clearWhenHidden',
        'validateOn',
        'validationDebounceMs',
        'rules',
        'validationMessages',
        'messages',
        'validationAttribute',
        'softRules',
        'softValidationMessages',
        'softValidationMode',
        'options',
        'visibleWhen',
        'hiddenWhen',
        'disabledWhen',
        'readonlyWhen',
        'requiredWhen',
        'conditions',
        'formula',
        'aliasFrom',
        'aliases',
        'deprecated',
        'sensitive',
        'redacted',
        'encrypted',
        'excludeFromDrafts',
        'excludeFromAutosave',
        'inputMask',
        'unmaskOnSubmit',
        'translateLabel',
        'locale',
        'timezone',
    ];

    /** @var list<string> */
    private const ALLOWED_COMPONENT_PROP_KEYS = [
        'type',
        'minLength',
        'maxLength',
        'pattern',
        'autocomplete',
        'autofocus',
        'showCharacterCount',
        'rows',
        'cols',
        'autoResize',
        'min',
        'max',
        'step',
        'integer',
        'currency',
        'precision',
        'allowNegative',
        'revealable',
        'showStrengthMeter',
        'inline',
        'checkedValue',
        'uncheckedValue',
        'onLabel',
        'offLabel',
        'columns',
        'direction',
        'minItems',
        'maxItems',
        'showSelectAll',
        'card',
        'fullWidth',
        'size',
        'native',
        'allowCustom',
        'multiple',
        'emptyMessage',
        'minTags',
        'maxTags',
        'separator',
        'minDate',
        'maxDate',
        'format',
        'displayFormat',
        'disabledDates',
        'clearable',
        'minDateTime',
        'maxDateTime',
        'use24Hour',
        'maxSpanDays',
        'minTime',
        'maxTime',
        'accept',
        'maxFileSize',
        'maxFiles',
        'disk',
        'directory',
        'uploadMode',
        'previewable',
        'avatarMode',
        'minDimensions',
        'searchable',
        'paginated',
        'perPage',
        'optionTemplate',
        'waitingPlaceholder',
        'dependsOn',
        'dependencyBehavior',
        'collapsible',
        'collapsed',
        'gap',
        'ratios',
        'align',
        'justify',
        'wrap',
        'relationship',
        'reorderable',
        'cloneable',
        'itemLabel',
        'emptyState',
        'orderColumn',
        'stackOnMobile',
        'skippable',
        'optional',
        'activeTab',
        'collapseToAccordionOn',
        'typeKey',
        'dataKey',
        'addLabel',
        'blockNumbers',
        'sensitive',
    ];

    private readonly FormulaParser $formulaParser;

    /**
     * @param  list<string>  $allowedRelationships
     * @param  list<string>  $allowedDisks
     */
    public function __construct(
        private readonly ?FormBuilderRegistry $registry = null,
        private readonly int $maxDepth = self::MAX_DEPTH,
        private readonly int $maxNodes = self::MAX_NODES,
        ?FormulaParser $formulaParser = null,
        private readonly array $allowedRelationships = [],
        private readonly array $allowedDisks = [],
    ) {
        $this->formulaParser = $formulaParser ?? new FormulaParser;
    }

    /**
     * Hydrate a JSON-decoded list of schema node definitions into verified NodeContract instances.
     *
     * @param  array<mixed, mixed>  $definitions
     * @return list<NodeContract>
     *
     * @throws InvalidSchemaDefinitionException
     */
    public function hydrate(array $definitions): array
    {
        if (! array_is_list($definitions)) {
            throw new InvalidSchemaDefinitionException('Schema definition root must be a list of node objects.');
        }

        if ($this->maxDepth < 1 || $this->maxNodes < 1) {
            throw new InvalidSchemaDefinitionException('Hydrator depth and node count limits must be positive integers.');
        }

        $nodeCount = 0;
        $allowlist = $this->buildAllowlist();

        return $this->hydrateNodeList($definitions, 1, $nodeCount, 'schema', $allowlist);
    }

    /**
     * Assert that an array payload contains no forbidden magic or prototype-pollution keys.
     *
     * @param  array<mixed, mixed>  $payload
     *
     * @throws InvalidSchemaDefinitionException
     */
    public function assertSafeKeysRecursive(
        array $payload,
        string $path = 'root',
        int $maxDepth = self::MAX_KEY_SCAN_DEPTH,
        int &$visited = 0,
        int $depth = 0,
    ): void {
        if ($depth > $maxDepth) {
            throw new InvalidSchemaDefinitionException(
                "Payload exceeds maximum key-validation depth of {$maxDepth} at [{$path}].",
                ['path' => $path, 'maxDepth' => $maxDepth],
            );
        }

        foreach ($payload as $key => $value) {
            $visited++;
            if ($visited > self::MAX_KEY_SCAN_NODES) {
                throw new InvalidSchemaDefinitionException(
                    'Payload exceeds maximum key-validation node limit of '.self::MAX_KEY_SCAN_NODES." at [{$path}].",
                    ['path' => $path, 'maxNodes' => self::MAX_KEY_SCAN_NODES],
                );
            }

            if (is_string($key)) {
                $this->assertSafeKey($key, $path);
            }

            if (is_array($value)) {
                $this->assertSafeKeysRecursive($value, $path.'.'.$key, $maxDepth, $visited, $depth + 1);
            }
        }
    }

    /**
     * @param  list<mixed>  $definitions
     * @param  array<string, array{class: class-string, isBuiltin: bool}>  $allowlist
     * @return list<NodeContract>
     */
    private function hydrateNodeList(array $definitions, int $depth, int &$nodeCount, string $path, array $allowlist): array
    {
        if ($depth > $this->maxDepth) {
            throw new InvalidSchemaDefinitionException(
                "Schema definition exceeds maximum nesting depth of {$this->maxDepth} at [{$path}].",
                ['path' => $path, 'maxDepth' => $this->maxDepth],
            );
        }

        $nodes = [];
        foreach ($definitions as $index => $definition) {
            $nodePath = "{$path}[{$index}]";
            if (! is_array($definition) || ($definition !== [] && array_is_list($definition))) {
                throw new InvalidSchemaDefinitionException("Schema node at [{$nodePath}] must be an associative object.");
            }

            $nodes[] = $this->hydrateNode($definition, $depth, $nodeCount, $nodePath, $allowlist);
        }

        return $nodes;
    }

    /**
     * @param  array<mixed, mixed>  $definition
     * @param  array<string, array{class: class-string, isBuiltin: bool}>  $allowlist
     */
    private function hydrateNode(array $definition, int $depth, int &$nodeCount, string $path, array $allowlist): NodeContract
    {
        $nodeCount++;
        if ($nodeCount > $this->maxNodes) {
            throw new InvalidSchemaDefinitionException(
                "Schema definition exceeds maximum node count of {$this->maxNodes}.",
                ['path' => $path, 'maxNodes' => $this->maxNodes],
            );
        }

        foreach (array_keys($definition) as $key) {
            if (! is_string($key)) {
                throw new InvalidSchemaDefinitionException("Schema node at [{$path}] must only contain string keys.");
            }

            $this->assertSafeKey($key, $path);
        }

        $rawComponent = $definition['component'] ?? null;
        if (! is_string($rawComponent) || trim($rawComponent) === '') {
            throw new InvalidSchemaDefinitionException("Schema node at [{$path}] requires a non-empty string [component].");
        }

        $component = trim($rawComponent);
        $resolved = $this->resolveAllowedComponent($component, $path, $allowlist);

        $declaredNodeType = $definition['nodeType'] ?? null;
        if ($declaredNodeType !== null) {
            if (! is_string($declaredNodeType) || ! in_array($declaredNodeType, ['field', 'container', 'display'], true)) {
                throw new InvalidSchemaDefinitionException("Schema node at [{$path}] has invalid [nodeType].");
            }

            if ($declaredNodeType === 'container' && ! $resolved['isContainer']) {
                throw new InvalidSchemaDefinitionException("Component [{$component}] at [{$path}] is not a container.");
            }

            if ($declaredNodeType !== 'container' && $resolved['isContainer']) {
                throw new InvalidSchemaDefinitionException("Component [{$component}] at [{$path}] is a container and cannot use nodeType [{$declaredNodeType}].");
            }
        }

        $rawName = $definition['name'] ?? '';
        if (! is_string($rawName)) {
            throw new InvalidSchemaDefinitionException("Schema node at [{$path}] requires a string [name].");
        }

        $name = $this->validateNodeName($rawName, $resolved['requiresName'], $component, $path);
        $label = $definition['label'] ?? null;
        if ($label !== null && ! is_string($label)) {
            throw new InvalidSchemaDefinitionException("Schema node at [{$path}] requires a string [label].");
        }

        if (! $resolved['isContainer'] && array_key_exists('children', $definition)) {
            throw new InvalidSchemaDefinitionException("Non-container component [{$component}] at [{$path}] cannot define [children].");
        }

        if ($resolved['alias'] !== 'block_builder' && array_key_exists('blocks', $definition)) {
            throw new InvalidSchemaDefinitionException("Component [{$component}] at [{$path}] cannot define [blocks].");
        }

        if (! in_array($resolved['alias'], ['repeater', 'table_repeater'], true) && array_key_exists('pivotSchema', $definition)) {
            throw new InvalidSchemaDefinitionException("Component [{$component}] at [{$path}] cannot define [pivotSchema].");
        }

        /** @var array<string, mixed> $definition */
        $node = $this->instantiateNode($resolved['class'], $resolved['alias'], $resolved['isBuiltin'], $name, $label, $definition, $path);

        foreach ($definition as $key => $value) {
            if (in_array($key, self::ALLOWED_META_KEYS, true)) {
                continue;
            }

            if (in_array($key, self::ALLOWED_COMMON_SETTERS, true)) {
                $this->applyCommonSetter($node, $key, $value, $path);

                continue;
            }

            if (in_array($key, self::ALLOWED_COMPONENT_PROP_KEYS, true)) {
                $this->applyComponentProp($node, $key, $value, $path, $resolved['isBuiltin']);

                continue;
            }

            throw new InvalidSchemaDefinitionException(
                "Disallowed schema property [{$key}] on component [{$component}] at [{$path}].",
                ['path' => $path, 'property' => $key, 'component' => $component],
            );
        }

        if (array_key_exists('props', $definition)) {
            $props = $definition['props'];
            if (! is_array($props) || ($props !== [] && array_is_list($props))) {
                throw new InvalidSchemaDefinitionException("Property [props] at [{$path}] must be an associative object.");
            }

            $this->assertSafeKeysRecursive($props, "{$path}.props");

            foreach ($props as $propKey => $propValue) {
                if (! is_string($propKey)) {
                    throw new InvalidSchemaDefinitionException("Property keys inside [props] at [{$path}] must be strings.");
                }

                if ($propKey === 'sensitive') {
                    if ($node instanceof AbstractField && is_bool($propValue)) {
                        $node->sensitive($propValue);
                    }

                    continue;
                }

                if (in_array($propKey, self::ALLOWED_COMPONENT_PROP_KEYS, true)) {
                    $this->applyComponentProp($node, $propKey, $propValue, "{$path}.props", $resolved['isBuiltin']);

                    continue;
                }

                if ($resolved['isBuiltin']) {
                    throw new InvalidSchemaDefinitionException(
                        "Disallowed component prop [{$propKey}] on built-in component [{$component}] at [{$path}].",
                        ['path' => $path, 'prop' => $propKey, 'component' => $component],
                    );
                }
            }
        }

        if ($node instanceof AbstractContainer) {
            $this->hydrateContainerChildren($node, $definition, $depth, $nodeCount, $path, $allowlist);
        }

        return $node;
    }

    /**
     * @param  array<string, array{class: class-string, isBuiltin: bool}>  $allowlist
     * @return array{alias: string, class: class-string<NodeContract>, isContainer: bool, isBuiltin: bool, requiresName: bool}
     */
    private function resolveAllowedComponent(string $component, string $path, array $allowlist): array
    {
        $matchedAlias = null;
        if (array_key_exists($component, $allowlist)) {
            $matchedAlias = $component;
        } else {
            foreach ($allowlist as $alias => $entry) {
                if ($entry['class'] === $component) {
                    $matchedAlias = $alias;

                    break;
                }
            }
        }

        if ($matchedAlias === null) {
            throw new InvalidSchemaDefinitionException(
                "Unknown or disallowed schema component [{$component}] at [{$path}].",
                ['path' => $path, 'component' => $component],
            );
        }

        $entry = $allowlist[$matchedAlias];

        if ($entry['isBuiltin']) {
            if (array_key_exists($matchedAlias, self::BUILTIN_LAYOUTS)) {
                return [
                    'alias' => $matchedAlias,
                    'class' => self::BUILTIN_LAYOUTS[$matchedAlias],
                    'isContainer' => true,
                    'isBuiltin' => true,
                    'requiresName' => in_array($matchedAlias, ['repeater', 'table_repeater', 'step', 'block_builder'], true),
                ];
            }

            if (array_key_exists($matchedAlias, self::BUILTIN_FIELDS)) {
                return [
                    'alias' => $matchedAlias,
                    'class' => self::BUILTIN_FIELDS[$matchedAlias],
                    'isContainer' => false,
                    'isBuiltin' => true,
                    'requiresName' => true,
                ];
            }
        }

        $class = $entry['class'];

        if (! class_exists($class) || ! is_a($class, NodeContract::class, true)) {
            throw new InvalidSchemaDefinitionException(
                "Registered component [{$matchedAlias}] class [{$class}] must implement ".NodeContract::class.'.',
                ['path' => $path, 'component' => $matchedAlias],
            );
        }

        $reflection = new ReflectionClass($class);
        if ($reflection->isAbstract() || $reflection->isInterface()) {
            throw new InvalidSchemaDefinitionException(
                "Registered component [{$matchedAlias}] class [{$class}] must be instantiable.",
                ['path' => $path, 'component' => $matchedAlias],
            );
        }

        $isContainer = is_a($class, ContainerContract::class, true);
        $requiresName = ! $isContainer || in_array($matchedAlias, ['repeater', 'table_repeater', 'step', 'block_builder'], true);

        return [
            'alias' => $matchedAlias,
            'class' => $class,
            'isContainer' => $isContainer,
            'isBuiltin' => false,
            'requiresName' => $requiresName,
        ];
    }

    /**
     * @return array<string, array{class: class-string, isBuiltin: bool}>
     */
    private function buildAllowlist(): array
    {
        /** @var array<string, array{class: class-string, isBuiltin: bool}> $allowlist */
        $allowlist = [];

        foreach (self::BUILTIN_FIELDS as $alias => $class) {
            $allowlist[$alias] = ['class' => $class, 'isBuiltin' => true];
        }

        foreach (self::BUILTIN_LAYOUTS as $alias => $class) {
            $allowlist[$alias] = ['class' => $class, 'isBuiltin' => true];
        }

        if ($this->registry !== null) {
            foreach ($this->registry->getFields() as $alias => $class) {
                $allowlist[$alias] = ['class' => $class, 'isBuiltin' => false];
            }

            foreach ($this->registry->getLayouts() as $alias => $class) {
                $allowlist[$alias] = ['class' => $class, 'isBuiltin' => false];
            }
        }

        return $allowlist;
    }

    /**
     * @param  class-string<NodeContract>  $class
     * @param  array<string, mixed>  $definition
     */
    private function instantiateNode(
        string $class,
        string $alias,
        bool $isBuiltin,
        string $name,
        ?string $label,
        array $definition,
        string $path,
    ): NodeContract {
        if ($isBuiltin) {
            if (array_key_exists($alias, self::BUILTIN_LAYOUTS)) {
                return $this->instantiateBuiltinLayout($alias, $name, $label, $definition, $path);
            }

            if (is_subclass_of($class, AbstractField::class)) {
                return $class::make($name);
            }
        }

        if (is_subclass_of($class, AbstractField::class)) {
            return $class::make($name);
        }

        if (is_subclass_of($class, AbstractDisplayElement::class)) {
            return $class::make($name);
        }

        $reflection = new ReflectionClass($class);
        if ($reflection->hasMethod('make')) {
            $make = $reflection->getMethod('make');
            if ($make->isPublic() && $make->isStatic()) {
                $requiredParams = $make->getNumberOfRequiredParameters();
                $totalParams = $make->getNumberOfParameters();

                if ($requiredParams <= 1 && $totalParams >= 1) {
                    $instance = $make->invoke(null, $name);
                } elseif ($requiredParams === 0) {
                    $instance = $make->invoke(null);
                } else {
                    throw new InvalidSchemaDefinitionException("Custom component [{$alias}] factory make() requires unsupported parameters at [{$path}].");
                }

                if ($instance instanceof NodeContract) {
                    return $instance;
                }

                throw new InvalidSchemaDefinitionException("Custom component [{$alias}] factory did not return a NodeContract at [{$path}].");
            }
        }

        $constructor = $reflection->getConstructor();
        if ($constructor === null || ($constructor->isPublic() && $constructor->getNumberOfRequiredParameters() === 0 && $constructor->getNumberOfParameters() === 0)) {
            $instance = $reflection->newInstance();
        } elseif ($constructor->isPublic() && $constructor->getNumberOfRequiredParameters() <= 1 && $constructor->getNumberOfParameters() >= 1) {
            $instance = $reflection->newInstance($name);
        } else {
            throw new InvalidSchemaDefinitionException("Custom component [{$alias}] cannot be safely instantiated at [{$path}].");
        }

        return $instance;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function instantiateBuiltinLayout(string $alias, string $name, ?string $label, array $definition, string $path): AbstractContainer
    {
        $props = is_array($definition['props'] ?? null) ? $definition['props'] : [];

        return match ($alias) {
            'section' => Section::make($label ?? '', $name),
            'fieldset' => Fieldset::make($label ?? '', $name),
            'grid' => Grid::make(
                $this->extractResponsiveInt($props['columns'] ?? $definition['columns'] ?? 12, allowFull: false, default: 12, path: $path),
                $name,
            ),
            'columns' => Columns::make(
                $this->extractResponsiveInt($props['columns'] ?? $definition['columns'] ?? 2, allowFull: false, default: 2, path: $path),
                $name,
            ),
            'flex' => Flex::make($name),
            'group' => Group::make($name),
            'repeater' => Repeater::make($name),
            'table_repeater' => TableRepeater::make($name),
            'tabs' => Tabs::make($name),
            'tab' => $this->instantiateTab($label, $name, $path),
            'step' => Step::make($name, $label),
            'block_builder' => BlockBuilder::make($name),
            default => throw new InvalidSchemaDefinitionException("Unsupported layout component [{$alias}] at [{$path}]."),
        };
    }

    private function instantiateTab(?string $label, string $name, string $path): Tab
    {
        $resolvedLabel = $label ?? $name;
        if (trim($resolvedLabel) === '') {
            throw new InvalidSchemaDefinitionException("Layout component [tab] at [{$path}] requires a non-empty [label] or [name].");
        }

        return Tab::make($resolvedLabel, $name);
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, array{class: class-string, isBuiltin: bool}>  $allowlist
     */
    private function hydrateContainerChildren(
        AbstractContainer $container,
        array $definition,
        int $depth,
        int &$nodeCount,
        string $path,
        array $allowlist,
    ): void {
        if ($container instanceof BlockBuilder && array_key_exists('blocks', $definition)) {
            $rawBlocks = $definition['blocks'];
            if (! is_array($rawBlocks) || ! array_is_list($rawBlocks)) {
                throw new InvalidSchemaDefinitionException("Property [blocks] on BlockBuilder at [{$path}] must be a list.");
            }

            /** @var list<BlockContract> $blocks */
            $blocks = [];
            foreach ($rawBlocks as $blockIndex => $rawBlock) {
                $blockPath = "{$path}.blocks[{$blockIndex}]";
                $nodeCount++;
                if ($nodeCount > $this->maxNodes) {
                    throw new InvalidSchemaDefinitionException(
                        "Schema definition exceeds maximum node count of {$this->maxNodes}.",
                        ['path' => $blockPath, 'maxNodes' => $this->maxNodes],
                    );
                }

                if (! is_array($rawBlock) || ($rawBlock !== [] && array_is_list($rawBlock))) {
                    throw new InvalidSchemaDefinitionException("Block definition at [{$blockPath}] must be an associative object.");
                }

                foreach (array_keys($rawBlock) as $blockKey) {
                    if (! is_string($blockKey)) {
                        throw new InvalidSchemaDefinitionException("Block definition at [{$blockPath}] must only contain string keys.");
                    }

                    $this->assertSafeKey($blockKey, $blockPath);
                }

                $blockType = $rawBlock['type'] ?? null;
                if (! is_string($blockType) || $blockType === '' || preg_match('/^(?!__)[A-Za-z0-9_][A-Za-z0-9_-]{0,63}\z/', $blockType) !== 1) {
                    throw new InvalidSchemaDefinitionException("Block definition at [{$blockPath}] requires a safe string [type].");
                }

                $blockLabel = $rawBlock['label'] ?? null;
                if ($blockLabel !== null && ! is_string($blockLabel)) {
                    throw new InvalidSchemaDefinitionException("Block definition at [{$blockPath}] requires a string [label].");
                }

                $blockSchemaRaw = $rawBlock['schema'] ?? $rawBlock['children'] ?? [];
                if (! is_array($blockSchemaRaw) || ! array_is_list($blockSchemaRaw)) {
                    throw new InvalidSchemaDefinitionException("Block definition at [{$blockPath}] requires a list [schema].");
                }

                $blockChildren = $this->hydrateNodeList($blockSchemaRaw, $depth + 1, $nodeCount, "{$blockPath}.schema", $allowlist);

                try {
                    $blocks[] = Block::make($blockType, $blockLabel)->schema($blockChildren);
                } catch (InvalidArgumentException|ValueError $exception) {
                    throw new InvalidSchemaDefinitionException($exception->getMessage(), ['path' => $blockPath], $exception);
                }
            }

            try {
                $container->blocks($blocks);
            } catch (InvalidArgumentException|ValueError $exception) {
                throw new InvalidSchemaDefinitionException($exception->getMessage(), ['path' => $path], $exception);
            }
        }

        if ($container instanceof Repeater && array_key_exists('pivotSchema', $definition)) {
            $rawPivot = $definition['pivotSchema'];
            if (! is_array($rawPivot) || ! array_is_list($rawPivot)) {
                throw new InvalidSchemaDefinitionException("Property [pivotSchema] at [{$path}] must be a list.");
            }

            $container->pivotSchema($this->hydrateNodeList($rawPivot, $depth + 1, $nodeCount, "{$path}.pivotSchema", $allowlist));
        }

        if (! array_key_exists('children', $definition)) {
            return;
        }

        $rawChildren = $definition['children'];
        if (! is_array($rawChildren) || ! array_is_list($rawChildren)) {
            throw new InvalidSchemaDefinitionException("Property [children] at [{$path}] must be a list.");
        }

        $container->schema($this->hydrateNodeList($rawChildren, $depth + 1, $nodeCount, "{$path}.children", $allowlist));
    }

    private function applyCommonSetter(NodeContract $node, string $key, mixed $value, string $path): void
    {
        try {
            match ($key) {
                'label' => $this->applyLabel($node, $value, $path),
                'description' => $this->applyDescription($node, $value, $path),
                'hint' => $node instanceof AbstractField ? $node->hint($this->nullableString($value, $key, $path)) : null,
                'placeholder' => $node instanceof AbstractField ? $node->placeholder($this->nullableString($value, $key, $path)) : null,
                'tooltip' => $node instanceof AbstractField ? $node->tooltip($this->nullableString($value, $key, $path)) : null,
                'prefix' => $this->applyPrefix($node, $value, $path),
                'suffix' => $node instanceof AbstractField ? $node->suffix($this->nullableString($value, $key, $path)) : null,
                'icon' => $this->applyIcon($node, $value, $path),
                'path' => $this->applyPath($node, $value, $path),
                'default' => $this->applyDefault($node, $value, $path),
                'required' => $node instanceof AbstractField ? $node->required($this->bool($value, $key, $path)) : null,
                'disabled' => $this->applyDisabled($node, $value, $path),
                'readonly' => $this->applyReadonly($node, $value, $path),
                'dehydrated' => $node instanceof AbstractField ? $node->dehydrated($this->bool($value, $key, $path)) : null,
                'columnSpan' => $this->applyColumnSpan($node, $value, $path),
                'columnStart' => $this->applyColumnStart($node, $value, $path),
                'labelPosition' => $this->applyLabelPosition($node, $value, $path),
                'wrapperClass' => $node instanceof AbstractField ? $node->wrapperClass($this->nullableString($value, $key, $path)) : null,
                'inputClass' => $node instanceof AbstractField ? $node->inputClass($this->nullableString($value, $key, $path)) : null,
                'copyable' => $node instanceof AbstractField ? $node->copyable($this->bool($value, $key, $path)) : null,
                'clearWhenHidden' => $this->applyClearWhenHidden($node, $value, $path),
                'validateOn' => $this->applyValidateOn($node, $value, $path),
                'validationDebounceMs' => $node instanceof AbstractField ? $node->validationDebounce($this->nullableInt($value, $key, $path)) : null,
                'rules' => $this->applyRules($node, $value, $path),
                'validationMessages', 'messages' => $this->applyValidationMessages($node, $value, $key, $path),
                'validationAttribute' => $node instanceof AbstractField ? $node->validationAttribute($this->nullableString($value, $key, $path)) : null,
                'softRules' => $this->applySoftRules($node, $value, $path),
                'softValidationMessages' => $this->applySoftValidationMessages($node, $value, $path),
                'softValidationMode' => $this->applySoftValidationMode($node, $value, $path),
                'options' => $this->applyOptions($node, $value, $path),
                'visibleWhen' => $this->applyVisibilityCondition($node, 'visibleWhen', $value, $path),
                'hiddenWhen' => $this->applyVisibilityCondition($node, 'hiddenWhen', $value, $path),
                'disabledWhen' => $this->applyAstCondition($node, 'disabledWhen', $value, $path),
                'readonlyWhen' => $this->applyAstCondition($node, 'readonlyWhen', $value, $path),
                'requiredWhen' => $this->applyRequiredCondition($node, $value, $path),
                'conditions' => $this->applyConditionsMap($node, $value, $path),
                'formula' => $this->applyFormula($node, $value, $path),
                'aliasFrom', 'aliases' => $node instanceof AbstractField ? $node->aliasFrom($this->stringList($value, $key, $path)) : null,
                'deprecated' => $node instanceof AbstractField && $value !== null ? $node->deprecated($this->string($value, $key, $path)) : null,
                'sensitive' => $node instanceof AbstractField ? $node->sensitive($this->bool($value, $key, $path)) : null,
                'redacted' => $node instanceof AbstractField ? $node->redacted($this->bool($value, $key, $path)) : null,
                'encrypted' => $node instanceof AbstractField ? $node->encrypted($this->bool($value, $key, $path)) : null,
                'excludeFromDrafts' => $node instanceof AbstractField ? $node->excludeFromDrafts($this->bool($value, $key, $path)) : null,
                'excludeFromAutosave' => $node instanceof AbstractField ? $node->excludeFromAutosave($this->bool($value, $key, $path)) : null,
                'inputMask' => $node instanceof AbstractField ? $node->inputMask($this->nullableString($value, $key, $path), $node->shouldUnmaskOnSubmit()) : null,
                'unmaskOnSubmit' => $node instanceof AbstractField ? $node->unmaskOnSubmit($this->bool($value, $key, $path)) : null,
                'translateLabel' => $node instanceof AbstractField ? $node->translateLabel($this->bool($value, $key, $path)) : null,
                'locale' => $node instanceof AbstractField ? $node->locale($this->nullableString($value, $key, $path)) : null,
                'timezone' => $node instanceof AbstractField ? $node->timezone($this->nullableString($value, $key, $path)) : null,
                default => null,
            };
        } catch (InvalidArgumentException|ValueError|FormulaException $exception) {
            throw new InvalidSchemaDefinitionException(
                "Invalid value for [{$key}] at [{$path}]: ".$exception->getMessage(),
                ['path' => $path, 'property' => $key],
                $exception,
            );
        }
    }

    private function applyComponentProp(NodeContract $node, string $key, mixed $value, string $path, bool $isBuiltin): void
    {
        try {
            $applied = $this->applyFieldProp($node, $key, $value, $path)
                || $this->applyOptionFieldProp($node, $key, $value, $path)
                || $this->applyContainerProp($node, $key, $value, $path);

            if (! $applied && $isBuiltin) {
                throw new InvalidSchemaDefinitionException(
                    "Property [{$key}] is not supported on component [{$node->getName()}] at [{$path}].",
                    ['path' => $path, 'property' => $key],
                );
            }
        } catch (InvalidArgumentException|ValueError $exception) {
            throw new InvalidSchemaDefinitionException(
                "Invalid value for [{$key}] at [{$path}]: ".$exception->getMessage(),
                ['path' => $path, 'property' => $key],
                $exception,
            );
        }
    }

    private function applyFieldProp(NodeContract $node, string $key, mixed $value, string $path): bool
    {
        if ($node instanceof TextInput) {
            return match ($key) {
                'type' => (function () use ($node, $value, $key, $path): bool {
                    $type = $this->string($value, $key, $path);
                    if (! in_array($type, self::ALLOWED_TEXT_TYPES, true)) {
                        throw new InvalidSchemaDefinitionException("Unsupported TextInput type [{$type}] at [{$path}].");
                    }
                    $node->type($type);

                    return true;
                })(),
                'minLength' => $this->invoke(fn () => $node->minLength($this->nullableInt($value, $key, $path))),
                'maxLength' => $this->invoke(fn () => $node->maxLength($this->nullableInt($value, $key, $path))),
                'pattern' => $this->invoke(fn () => $node->pattern($this->nullableString($value, $key, $path))),
                'autocomplete' => $this->invoke(fn () => $node->autocomplete($this->nullableString($value, $key, $path))),
                'autofocus' => $this->invoke(fn () => $node->autofocus($this->bool($value, $key, $path))),
                'showCharacterCount' => $this->invoke(fn () => $node->showCharacterCount($this->bool($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Textarea) {
            return match ($key) {
                'rows' => $this->invoke(fn () => $node->rows($this->int($value, $key, $path))),
                'cols' => $this->invoke(fn () => $node->cols($this->nullableInt($value, $key, $path))),
                'minLength' => $this->invoke(fn () => $node->minLength($this->nullableInt($value, $key, $path))),
                'maxLength' => $this->invoke(fn () => $node->maxLength($this->nullableInt($value, $key, $path))),
                'autoResize' => $this->invoke(fn () => $node->autoResize($this->bool($value, $key, $path))),
                'showCharacterCount' => $this->invoke(fn () => $node->showCharacterCount($this->bool($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof NumberInput) {
            return match ($key) {
                'min' => $this->invoke(fn () => $node->min($this->nullableNumber($value, $key, $path))),
                'max' => $this->invoke(fn () => $node->max($this->nullableNumber($value, $key, $path))),
                'step' => $this->invoke(fn () => $node->step($this->nullableNumberOrString($value, $key, $path))),
                'integer' => $this->invoke(fn () => $node->integer($this->bool($value, $key, $path))),
                'autocomplete' => $this->invoke(fn () => $node->autocomplete($this->nullableString($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof CurrencyInput) {
            return match ($key) {
                'currency' => $this->invoke(fn () => $node->currency($this->string($value, $key, $path))),
                'min' => $this->invoke(fn () => $node->min($this->nullableNumber($value, $key, $path))),
                'max' => $this->invoke(fn () => $node->max($this->nullableNumber($value, $key, $path))),
                'precision' => $this->invoke(fn () => $node->precision($this->int($value, $key, $path))),
                'allowNegative' => $this->invoke(fn () => $node->allowNegative($this->bool($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof PasswordInput) {
            return match ($key) {
                'revealable' => $this->invoke(fn () => $node->revealable($this->bool($value, $key, $path))),
                'showStrengthMeter' => $this->invoke(fn () => $node->showStrengthMeter($this->bool($value, $key, $path))),
                'minLength' => $this->invoke(fn () => $node->minLength($this->nullableInt($value, $key, $path))),
                'maxLength' => $this->invoke(fn () => $node->maxLength($this->nullableInt($value, $key, $path))),
                'autocomplete' => $this->invoke(fn () => $node->autocomplete($this->nullableString($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Checkbox) {
            return match ($key) {
                'inline' => $this->invoke(fn () => $node->inline($this->bool($value, $key, $path))),
                'checkedValue' => $this->invoke(fn () => $node->checkedValue($this->scalarOrNull($value, $key, $path))),
                'uncheckedValue' => $this->invoke(fn () => $node->uncheckedValue($this->scalarOrNull($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Toggle) {
            return match ($key) {
                'onLabel' => $this->invoke(fn () => $node->onLabel($this->nullableString($value, $key, $path))),
                'offLabel' => $this->invoke(fn () => $node->offLabel($this->nullableString($value, $key, $path))),
                'inline' => $this->invoke(fn () => $node->inline($this->bool($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof CheckboxGroup) {
            return match ($key) {
                'columns' => $this->invoke(fn () => $node->columns($this->int($value, $key, $path))),
                'direction' => $this->invoke(fn () => $node->direction($this->string($value, $key, $path))),
                'minItems' => $this->invoke(fn () => $node->minItems($this->nullableInt($value, $key, $path))),
                'maxItems' => $this->invoke(fn () => $node->maxItems($this->nullableInt($value, $key, $path))),
                'showSelectAll' => $this->invoke(fn () => $node->showSelectAll($this->bool($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof RadioGroup) {
            return match ($key) {
                'columns' => $this->invoke(fn () => $node->columns($this->int($value, $key, $path))),
                'direction' => $this->invoke(fn () => $node->direction($this->string($value, $key, $path))),
                'card' => $this->invoke(fn () => $node->card($this->bool($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof SegmentedControl) {
            return match ($key) {
                'fullWidth' => $this->invoke(fn () => $node->fullWidth($this->bool($value, $key, $path))),
                'size' => $this->invoke(fn () => $node->size($this->string($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Select && $key === 'native') {
            $node->native($this->bool($value, $key, $path));

            return true;
        }

        if ($node instanceof MultiSelect) {
            return match ($key) {
                'minItems' => $this->invoke(fn () => $node->minItems($this->nullableInt($value, $key, $path))),
                'maxItems' => $this->invoke(fn () => $node->maxItems($this->nullableInt($value, $key, $path))),
                'showSelectAll' => $this->invoke(fn () => $node->showSelectAll($this->bool($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Combobox) {
            return match ($key) {
                'allowCustom' => $this->invoke(fn () => $node->allowCustom($this->bool($value, $key, $path))),
                'multiple' => $this->invoke(fn () => $node->multiple($this->bool($value, $key, $path))),
                'emptyMessage' => $this->invoke(fn () => $node->emptyMessage($this->nullableString($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof TagInput) {
            return match ($key) {
                'minTags' => $this->invoke(fn () => $node->minTags($this->nullableInt($value, $key, $path))),
                'maxTags' => $this->invoke(fn () => $node->maxTags($this->nullableInt($value, $key, $path))),
                'allowCustom' => $this->invoke(fn () => $node->allowCustom($this->bool($value, $key, $path))),
                'separator' => $this->invoke(fn () => $node->separator($this->string($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof DatePicker) {
            return match ($key) {
                'minDate' => $this->invoke(fn () => $node->minDate($this->nullableString($value, $key, $path))),
                'maxDate' => $this->invoke(fn () => $node->maxDate($this->nullableString($value, $key, $path))),
                'format' => $this->invoke(fn () => $node->format($this->string($value, $key, $path))),
                'displayFormat' => $this->invoke(fn () => $node->displayFormat($this->nullableString($value, $key, $path))),
                'disabledDates' => $this->invoke(fn () => $node->disabledDates($this->stringList($value, $key, $path))),
                'clearable' => $this->invoke(fn () => $node->clearable($this->bool($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof DateTimePicker) {
            return match ($key) {
                'minDateTime' => $this->invoke(fn () => $node->minDateTime($this->nullableString($value, $key, $path))),
                'maxDateTime' => $this->invoke(fn () => $node->maxDateTime($this->nullableString($value, $key, $path))),
                'format' => $this->invoke(fn () => $node->format($this->string($value, $key, $path))),
                'displayFormat' => $this->invoke(fn () => $node->displayFormat($this->nullableString($value, $key, $path))),
                'use24Hour' => $this->invoke(fn () => $node->use24Hour($this->bool($value, $key, $path))),
                'step' => $this->invoke(fn () => $node->step($this->int($value, $key, $path))),
                'clearable' => $this->invoke(fn () => $node->clearable($this->bool($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof DateRangePicker) {
            return match ($key) {
                'maxSpanDays' => $this->invoke(fn () => $node->maxSpanDays($this->nullableInt($value, $key, $path))),
                'minDate' => $this->invoke(fn () => $node->minDate($this->nullableString($value, $key, $path))),
                'maxDate' => $this->invoke(fn () => $node->maxDate($this->nullableString($value, $key, $path))),
                'format' => $this->invoke(fn () => $node->format($this->string($value, $key, $path))),
                'displayFormat' => $this->invoke(fn () => $node->displayFormat($this->nullableString($value, $key, $path))),
                'clearable' => $this->invoke(fn () => $node->clearable($this->bool($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof TimePicker) {
            return match ($key) {
                'minTime' => $this->invoke(fn () => $node->minTime($this->nullableString($value, $key, $path))),
                'maxTime' => $this->invoke(fn () => $node->maxTime($this->nullableString($value, $key, $path))),
                'step' => $this->invoke(fn () => $node->step($this->int($value, $key, $path))),
                'use24Hour' => $this->invoke(fn () => $node->use24Hour($this->bool($value, $key, $path))),
                'format' => $this->invoke(fn () => $node->format($this->string($value, $key, $path))),
                'clearable' => $this->invoke(fn () => $node->clearable($this->bool($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof FileUpload) {
            if ($node instanceof ImageUpload) {
                if ($key === 'avatarMode') {
                    $node->avatarMode($this->bool($value, $key, $path));

                    return true;
                }

                if ($key === 'minDimensions') {
                    $this->applyMinDimensions($node, $value, $path);

                    return true;
                }
            }

            return match ($key) {
                'multiple' => $this->invoke(fn () => $node->multiple($this->bool($value, $key, $path))),
                'accept' => $this->invoke(fn () => $node->accept($this->stringOrStringList($value, $key, $path))),
                'maxFileSize' => $this->invoke(fn () => $node->maxFileSize($this->int($value, $key, $path))),
                'maxFiles' => $this->invoke(fn () => $node->maxFiles($this->nullableInt($value, $key, $path))),
                'disk' => $this->invoke(fn () => $node->disk($this->validatedAllowedDisk($value, $path))),
                'directory' => $this->invoke(fn () => $node->directory($this->safeDirectory($value, $path))),
                'uploadMode' => $this->invoke(fn () => $node->uploadMode($this->string($value, $key, $path))),
                'previewable' => $this->invoke(fn () => $node->previewable($this->bool($value, $key, $path))),
                default => false,
            };
        }

        return false;
    }

    private function applyOptionFieldProp(NodeContract $node, string $key, mixed $value, string $path): bool
    {
        if (! $node instanceof AbstractOptionField) {
            return false;
        }

        return match ($key) {
            'searchable' => $this->invoke(fn () => $node->searchable($this->bool($value, $key, $path))),
            'clearable' => $this->invoke(fn () => $node->clearable($this->bool($value, $key, $path))),
            'paginated' => $this->invoke(fn () => $node->paginated($this->bool($value, $key, $path))),
            'perPage' => $this->invoke(fn () => $node->paginated($node->isPaginated(), $this->int($value, $key, $path))),
            'optionTemplate' => $this->invoke(fn () => $node->optionTemplate(OptionTemplate::from($this->string($value, $key, $path)))),
            'waitingPlaceholder' => $this->invoke(fn () => $node->waitingPlaceholder($this->nullableString($value, $key, $path))),
            'dependsOn' => $this->invoke(fn () => $node->dependsOn($this->stringOrStringList($value, $key, $path))),
            'dependencyBehavior' => $this->invoke(fn () => $node->onDependencyChange(DependencyBehavior::from($this->string($value, $key, $path)))),
            default => false,
        };
    }

    private function applyContainerProp(NodeContract $node, string $key, mixed $value, string $path): bool
    {
        if ($node instanceof Section) {
            return match ($key) {
                'collapsible' => $this->invoke(fn () => $node->collapsible($this->bool($value, $key, $path))),
                'collapsed' => $this->invoke(fn () => $node->collapsed($this->bool($value, $key, $path))),
                'columns' => $this->invoke(fn () => $node->columns($value === null ? null : $this->extractResponsiveInt($value, allowFull: false, default: 12, path: $path))),
                'gap' => $this->invoke(fn () => $node->gap($this->int($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Fieldset) {
            return match ($key) {
                'columns' => $this->invoke(fn () => $node->columns($value === null ? null : $this->extractResponsiveInt($value, allowFull: false, default: 12, path: $path))),
                'gap' => $this->invoke(fn () => $node->gap($this->int($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Grid) {
            return match ($key) {
                'columns' => $this->invoke(fn () => $node->columns($this->extractResponsiveInt($value, allowFull: false, default: 12, path: $path))),
                'gap' => $this->invoke(fn () => $node->gap($this->int($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Columns) {
            return match ($key) {
                'columns' => $this->invoke(fn () => $node->columns($this->extractResponsiveInt($value, allowFull: false, default: 2, path: $path))),
                'ratios' => $this->invoke(fn () => $node->ratios($this->nullableIntList($value, $key, $path))),
                'gap' => $this->invoke(fn () => $node->gap($this->int($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Flex) {
            return match ($key) {
                'direction' => $this->invoke(fn () => $node->direction($this->string($value, $key, $path))),
                'align' => $this->invoke(fn () => $node->align($this->string($value, $key, $path))),
                'justify' => $this->invoke(fn () => $node->justify($this->string($value, $key, $path))),
                'wrap' => $this->invoke(fn () => $node->wrap($this->bool($value, $key, $path))),
                'gap' => $this->invoke(fn () => $node->gap($this->int($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Group) {
            return match ($key) {
                'relationship' => $this->invoke(fn () => $node->relationship($this->validatedAllowedRelationship($value, $path))),
                'columns' => $this->invoke(fn () => $node->columns($value === null ? null : $this->extractResponsiveInt($value, allowFull: false, default: 12, path: $path))),
                'gap' => $this->invoke(fn () => $node->gap($this->int($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Repeater) {
            if ($node instanceof TableRepeater && $key === 'stackOnMobile') {
                if (is_bool($value) || is_string($value)) {
                    $node->stackOnMobile($value);

                    return true;
                }

                throw new InvalidSchemaDefinitionException("Property [stackOnMobile] at [{$path}] must be a boolean or breakpoint string.");
            }

            return match ($key) {
                'minItems' => $this->invoke(fn () => $node->minItems($this->nullableInt($value, $key, $path))),
                'maxItems' => $this->invoke(fn () => $node->maxItems($this->nullableInt($value, $key, $path))),
                'reorderable' => $this->invoke(fn () => $node->reorderable($this->bool($value, $key, $path))),
                'collapsible' => $this->invoke(fn () => $node->collapsible($this->bool($value, $key, $path))),
                'cloneable' => $this->invoke(fn () => $node->cloneable($this->bool($value, $key, $path))),
                'itemLabel' => $this->invoke(fn () => $node->itemLabel($this->nullableString($value, $key, $path))),
                'emptyState' => $this->invoke(fn () => $node->emptyState($this->nullableString($value, $key, $path))),
                'relationship' => $this->invoke(fn () => $node->relationship($this->validatedAllowedRelationship($value, $path))),
                'orderColumn' => $this->invoke(fn () => $node->orderColumn($this->nullableString($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Step) {
            return match ($key) {
                'skippable' => $this->invoke(fn () => $node->skippable($this->bool($value, $key, $path))),
                'optional' => $this->invoke(fn () => $node->optional($this->bool($value, $key, $path))),
                'columns' => $this->invoke(fn () => $node->columns($value === null ? null : $this->extractResponsiveInt($value, allowFull: false, default: 12, path: $path))),
                'gap' => $this->invoke(fn () => $node->gap($this->int($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Tab) {
            return match ($key) {
                'columns' => $this->invoke(fn () => $node->columns($value === null ? null : $this->extractResponsiveInt($value, allowFull: false, default: 12, path: $path))),
                'gap' => $this->invoke(fn () => $node->gap($this->int($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof Tabs) {
            return match ($key) {
                'activeTab' => $this->invoke(fn () => $node->activeTab($this->nullableString($value, $key, $path))),
                'collapseToAccordionOn' => $this->invoke(fn () => $node->collapseToAccordionOn($this->nullableString($value, $key, $path))),
                default => false,
            };
        }

        if ($node instanceof BlockBuilder) {
            return match ($key) {
                'typeKey' => $this->invoke(fn () => $node->typeKey($this->string($value, $key, $path))),
                'dataKey' => $this->invoke(fn () => $node->dataKey($this->string($value, $key, $path))),
                'minItems' => $this->invoke(fn () => $node->minItems($this->nullableInt($value, $key, $path))),
                'maxItems' => $this->invoke(fn () => $node->maxItems($this->nullableInt($value, $key, $path))),
                'reorderable' => $this->invoke(fn () => $node->reorderable($this->bool($value, $key, $path))),
                'collapsible' => $this->invoke(fn () => $node->collapsible($this->bool($value, $key, $path))),
                'cloneable' => $this->invoke(fn () => $node->cloneable($this->bool($value, $key, $path))),
                'addLabel' => $this->invoke(fn () => $node->addLabel($this->nullableString($value, $key, $path))),
                'emptyState' => $this->invoke(fn () => $node->emptyState($this->nullableString($value, $key, $path))),
                'blockNumbers' => $this->invoke(fn () => $node->blockNumbers($this->bool($value, $key, $path))),
                default => false,
            };
        }

        return false;
    }

    private function applyLabel(NodeContract $node, mixed $value, string $path): void
    {
        if ($node instanceof AbstractField) {
            if ($value !== null) {
                $node->label($this->string($value, 'label', $path));
            }
        } elseif ($node instanceof AbstractContainer) {
            $node->label($this->nullableString($value, 'label', $path));
        }
    }

    private function applyDescription(NodeContract $node, mixed $value, string $path): void
    {
        if ($node instanceof AbstractContainer || $node instanceof Checkbox || $node instanceof Toggle) {
            $node->description($this->nullableString($value, 'description', $path));
        }
    }

    private function applyPrefix(NodeContract $node, mixed $value, string $path): void
    {
        if ($node instanceof AbstractField || $node instanceof Group) {
            $node->prefix($this->nullableString($value, 'prefix', $path));
        }
    }

    private function applyIcon(NodeContract $node, mixed $value, string $path): void
    {
        if ($node instanceof AbstractField || $node instanceof AbstractContainer) {
            $node->icon($this->nullableString($value, 'icon', $path));
        }
    }

    private function applyPath(NodeContract $node, mixed $value, string $path): void
    {
        $resolved = $this->nullableString($value, 'path', $path);
        if ($resolved !== null) {
            $this->assertSafePath($resolved, $path);
        }

        if ($node instanceof AbstractField || $node instanceof AbstractDisplayElement) {
            if ($resolved !== null) {
                $node->path($resolved);
            }
        } elseif ($node instanceof AbstractContainer) {
            $node->path($resolved);
        }
    }

    private function applyDefault(NodeContract $node, mixed $value, string $path): void
    {
        if (! $node instanceof AbstractField) {
            return;
        }

        if (is_array($value)) {
            $this->assertSafeKeysRecursive($value, "{$path}.default");
        } elseif ($value !== null && ! is_scalar($value)) {
            throw new InvalidSchemaDefinitionException("Property [default] at [{$path}] must be a scalar, array, or null.");
        }

        $node->default($value);
    }

    private function applyDisabled(NodeContract $node, mixed $value, string $path): void
    {
        $bool = $this->bool($value, 'disabled', $path);
        if ($node instanceof AbstractField || $node instanceof AbstractContainer) {
            $node->disabled($bool);
        }
    }

    private function applyReadonly(NodeContract $node, mixed $value, string $path): void
    {
        $bool = $this->bool($value, 'readonly', $path);
        if ($node instanceof AbstractField || $node instanceof AbstractContainer) {
            $node->readonly($bool);
        }
    }

    private function applyColumnSpan(NodeContract $node, mixed $value, string $path): void
    {
        if ($value === null) {
            return;
        }

        $span = $this->extractResponsiveInt($value, allowFull: true, default: 12, path: $path);
        if ($node instanceof AbstractField || $node instanceof AbstractDisplayElement || $node instanceof AbstractContainer) {
            $node->columnSpan($span);
        }
    }

    private function applyColumnStart(NodeContract $node, mixed $value, string $path): void
    {
        if ($value === null) {
            return;
        }

        $start = $this->extractResponsiveInt($value, allowFull: false, default: 1, path: $path);
        if ($node instanceof AbstractField || $node instanceof AbstractDisplayElement || $node instanceof AbstractContainer) {
            $node->columnStart($start);
        }
    }

    private function applyLabelPosition(NodeContract $node, mixed $value, string $path): void
    {
        if (! $node instanceof AbstractField) {
            return;
        }

        $raw = $this->nullableString($value, 'labelPosition', $path);
        $node->labelPosition($raw !== null ? LabelPosition::from($raw) : null);
    }

    private function applyClearWhenHidden(NodeContract $node, mixed $value, string $path): void
    {
        $raw = $this->nullableString($value, 'clearWhenHidden', $path);
        if ($raw === null) {
            return;
        }

        $policy = ClearWhenHidden::from($raw);
        if ($node instanceof AbstractField || $node instanceof AbstractDisplayElement || $node instanceof AbstractContainer) {
            $node->clearWhenHidden($policy);
        }
    }

    private function applyValidateOn(NodeContract $node, mixed $value, string $path): void
    {
        if (! $node instanceof AbstractField) {
            return;
        }

        $raw = $this->nullableString($value, 'validateOn', $path);
        $node->validateOn($raw !== null ? ValidationMode::from($raw) : null);
    }

    private function applyRules(NodeContract $node, mixed $value, string $path): void
    {
        $rules = $this->normalizeRuleStrings($value, 'rules', $path);
        if ($node instanceof AbstractField || $node instanceof AbstractContainer) {
            $node->rules($rules);
        }
    }

    private function applySoftRules(NodeContract $node, mixed $value, string $path): void
    {
        $rules = $this->normalizeRuleStrings($value, 'softRules', $path);
        if ($node instanceof AbstractField || $node instanceof AbstractContainer) {
            $node->softRules($rules);
        }
    }

    private function applyValidationMessages(NodeContract $node, mixed $value, string $key, string $path): void
    {
        $messages = $this->stringMap($value, $key, $path);
        if ($node instanceof AbstractField || $node instanceof AbstractContainer) {
            $node->validationMessages($messages);
        }
    }

    private function applySoftValidationMessages(NodeContract $node, mixed $value, string $path): void
    {
        $messages = $this->stringMap($value, 'softValidationMessages', $path);
        if ($node instanceof AbstractField || $node instanceof AbstractContainer) {
            $node->softValidationMessages($messages);
        }
    }

    private function applySoftValidationMode(NodeContract $node, mixed $value, string $path): void
    {
        $raw = $this->nullableString($value, 'softValidationMode', $path);
        $mode = $raw !== null ? SoftValidationMode::from($raw) : null;
        if ($node instanceof AbstractField || $node instanceof AbstractContainer) {
            $node->softValidationMode($mode);
        }
    }

    private function applyOptions(NodeContract $node, mixed $value, string $path): void
    {
        if (! $node instanceof AbstractOptionField) {
            return;
        }

        if (! is_array($value)) {
            throw new InvalidSchemaDefinitionException("Property [options] at [{$path}] must be an array.");
        }

        $this->assertSafeKeysRecursive($value, "{$path}.options");

        foreach ($value as $optionKey => $entry) {
            if (is_string($entry) || is_int($entry)) {
                continue;
            }

            if (is_array($entry) && array_key_exists('value', $entry) && array_key_exists('label', $entry)) {
                if (! is_string($entry['value']) && ! is_int($entry['value'])) {
                    throw new InvalidSchemaDefinitionException("Option [value] at [{$path}.options.{$optionKey}] must be a string or integer.");
                }

                if (! is_scalar($entry['label'])) {
                    throw new InvalidSchemaDefinitionException("Option [label] at [{$path}.options.{$optionKey}] must be a scalar.");
                }

                continue;
            }

            throw new InvalidSchemaDefinitionException("Invalid option entry at [{$path}.options.{$optionKey}].");
        }

        $node->options($value);
    }

    private function applyVisibilityCondition(NodeContract $node, string $method, mixed $value, string $path): void
    {
        if ($value === null) {
            return;
        }

        $condition = $this->parseBoolOrCondition($value, $method, $path);
        if (! ($node instanceof AbstractField || $node instanceof AbstractDisplayElement || $node instanceof AbstractContainer)) {
            return;
        }

        if ($method === 'visibleWhen') {
            $node->visibleWhen($condition);
        } else {
            $node->hiddenWhen($condition);
        }
    }

    private function applyAstCondition(NodeContract $node, string $method, mixed $value, string $path): void
    {
        if ($value === null) {
            return;
        }

        $condition = $this->parseConditionAst($value, $method, $path);
        if (! ($node instanceof AbstractField || $node instanceof AbstractDisplayElement || $node instanceof AbstractContainer)) {
            return;
        }

        if ($method === 'disabledWhen') {
            $node->disabledWhen($condition);
        } else {
            $node->readonlyWhen($condition);
        }
    }

    private function applyRequiredCondition(NodeContract $node, mixed $value, string $path): void
    {
        if ($value === null || ! $node instanceof AbstractField) {
            return;
        }

        $node->requiredWhen($this->parseBoolOrCondition($value, 'requiredWhen', $path));
    }

    private function applyConditionsMap(NodeContract $node, mixed $value, string $path): void
    {
        if ($value === null) {
            return;
        }

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidSchemaDefinitionException("Property [conditions] at [{$path}] must be an associative object.");
        }

        $this->assertSafeKeysRecursive($value, "{$path}.conditions");

        foreach ($value as $conditionKey => $conditionValue) {
            match ($conditionKey) {
                'visible' => $this->applyVisibilityCondition($node, 'visibleWhen', $conditionValue, "{$path}.conditions"),
                'hidden' => $this->applyVisibilityCondition($node, 'hiddenWhen', $conditionValue, "{$path}.conditions"),
                'disabled' => $this->applyAstCondition($node, 'disabledWhen', $conditionValue, "{$path}.conditions"),
                'readonly' => $this->applyAstCondition($node, 'readonlyWhen', $conditionValue, "{$path}.conditions"),
                'required' => $this->applyRequiredCondition($node, $conditionValue, "{$path}.conditions"),
                'fetch' => null,
                default => throw new InvalidSchemaDefinitionException("Disallowed condition key [{$conditionKey}] at [{$path}.conditions]."),
            };
        }
    }

    private function applyFormula(NodeContract $node, mixed $value, string $path): void
    {
        if ($value === null || ! $node instanceof AbstractField) {
            return;
        }

        $expression = $this->string($value, 'formula', $path);
        $this->formulaParser->parse($expression);
        $node->formula($expression);
    }

    private function applyMinDimensions(ImageUpload $node, mixed $value, string $path): void
    {
        if (! is_array($value)) {
            throw new InvalidSchemaDefinitionException("Property [minDimensions] at [{$path}] must be an array.");
        }

        $width = $value['width'] ?? $value[0] ?? null;
        $height = $value['height'] ?? $value[1] ?? null;

        if (! is_int($width) || ! is_int($height) || $width < 1 || $height < 1) {
            throw new InvalidSchemaDefinitionException("Property [minDimensions] at [{$path}] requires positive integer width and height.");
        }

        $node->minDimensions($width, $height);
    }

    private function parseBoolOrCondition(mixed $value, string $key, string $path): bool|Condition
    {
        if (is_bool($value)) {
            return $value;
        }

        return $this->parseConditionAst($value, $key, $path);
    }

    private function parseConditionAst(mixed $value, string $key, string $path): Condition
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must be a valid condition AST object.");
        }

        $this->assertSafeKeysRecursive($value, "{$path}.{$key}");
        $this->assertConditionDepth($value, 1, "{$path}.{$key}");

        /** @var array<string, mixed> $value */
        return Condition::fromArray($value);
    }

    /**
     * @param  array<mixed, mixed>  $ast
     */
    private function assertConditionDepth(array $ast, int $depth, string $path, int &$visited = 0): void
    {
        $visited++;
        if ($visited > self::MAX_CONDITION_NODES) {
            throw new InvalidSchemaDefinitionException(
                'Condition AST exceeds maximum node count of '.self::MAX_CONDITION_NODES." at [{$path}].",
            );
        }

        if ($depth > self::MAX_CONDITION_DEPTH) {
            throw new InvalidSchemaDefinitionException('Condition AST exceeds maximum depth of '.self::MAX_CONDITION_DEPTH." at [{$path}].");
        }

        foreach (['and', 'or'] as $combinator) {
            if (array_key_exists($combinator, $ast) && is_array($ast[$combinator])) {
                foreach ($ast[$combinator] as $child) {
                    if (is_array($child)) {
                        $this->assertConditionDepth($child, $depth + 1, $path, $visited);
                    }
                }
            }
        }

        if (array_key_exists('not', $ast) && is_array($ast['not'])) {
            $this->assertConditionDepth($ast['not'], $depth + 1, $path, $visited);
        }
    }

    /**
     * @return list<string>
     */
    private function normalizeRuleStrings(mixed $value, string $key, string $path): array
    {
        if (is_string($value)) {
            $parts = array_values(array_filter(explode('|', $value), static fn (string $part): bool => $part !== ''));
        } elseif (is_array($value) && array_is_list($value)) {
            $parts = $value;
        } else {
            throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must be a rule string or list of rule strings.");
        }

        $rules = [];
        foreach ($parts as $index => $rule) {
            if (! is_string($rule) || trim($rule) === '' || preg_match('/[\x00-\x1F\x7F]/', $rule) === 1) {
                throw new InvalidSchemaDefinitionException("Rule [{$key}[{$index}]] at [{$path}] must be a safe non-empty string.");
            }

            $trimmedRule = trim($rule);
            $ruleParts = explode(':', $trimmedRule, 2);
            $ruleName = strtolower(trim($ruleParts[0]));

            if (in_array($ruleName, self::BLOCKED_RULES, true)) {
                throw new InvalidSchemaDefinitionException(
                    "Validation rule [{$ruleName}] is blocked in database schema definitions at [{$path}].",
                    ['path' => $path, 'rule' => $ruleName],
                );
            }

            if (! in_array($ruleName, self::ALLOWED_RULES, true)) {
                throw new InvalidSchemaDefinitionException(
                    "Validation rule [{$ruleName}] is not allowed in database schema definitions at [{$path}].",
                    ['path' => $path, 'rule' => $ruleName],
                );
            }

            if ($ruleName === 'regex' || $ruleName === 'not_regex') {
                $pattern = $ruleParts[1] ?? '';
                if ($pattern === '') {
                    throw new InvalidSchemaDefinitionException("Rule [{$ruleName}] at [{$path}] requires a non-empty pattern.");
                }

                if (strlen($pattern) > self::MAX_REGEX_LENGTH) {
                    throw new InvalidSchemaDefinitionException(
                        "Rule [{$ruleName}] pattern exceeds maximum length of ".self::MAX_REGEX_LENGTH." characters at [{$path}].",
                        ['path' => $path, 'rule' => $ruleName],
                    );
                }

                $this->assertSafeRegexPattern($pattern, $ruleName, $path);
            }

            $rules[] = $rule;
        }

        return $rules;
    }

    private function assertSafeRegexPattern(string $pattern, string $ruleName, string $path): void
    {
        $open = $pattern[0];
        $close = match ($open) {
            '(' => ')',
            '[' => ']',
            '{' => '}',
            '<' => '>',
            default => $open,
        };

        $length = strlen($pattern);
        $closePos = null;
        for ($i = 1; $i < $length; $i++) {
            if ($pattern[$i] === '\\') {
                $i++;

                continue;
            }

            if ($pattern[$i] === $close) {
                $closePos = $i;

                break;
            }
        }

        if ($closePos === null || $closePos === 1) {
            throw new InvalidSchemaDefinitionException("Rule [{$ruleName}] at [{$path}] contains a malformed regex delimiter.");
        }

        $body = substr($pattern, 1, $closePos - 1);
        $bodyLength = strlen($body);
        /** @var list<bool> $groupHasQuantifier */
        $groupHasQuantifier = [false];
        $inCharClass = false;
        $i = 0;

        while ($i < $bodyLength) {
            $char = $body[$i];

            if ($char === '\\') {
                $i += 2;

                continue;
            }

            if ($inCharClass) {
                if ($char === ']') {
                    $inCharClass = false;
                }
                $i++;

                continue;
            }

            if ($char === '[') {
                $inCharClass = true;
                $i++;

                continue;
            }

            if ($char === '(') {
                $groupHasQuantifier[] = false;
                $i++;
                if ($i + 1 < $bodyLength && $body[$i] === '?' && $body[$i + 1] === ':') {
                    $i += 2;
                }

                continue;
            }

            if ($char === ')' && count($groupHasQuantifier) > 1) {
                $hadInnerQuantifier = array_pop($groupHasQuantifier);
                $i++;
                $quantifierLen = $this->matchRepeatingQuantifierAt($body, $i);

                if ($quantifierLen > 0) {
                    if ($hadInnerQuantifier) {
                        throw new InvalidSchemaDefinitionException(
                            "Rule [{$ruleName}] contains nested quantifiers that risk catastrophic backtracking at [{$path}].",
                            ['path' => $path, 'rule' => $ruleName],
                        );
                    }

                    $groupHasQuantifier[count($groupHasQuantifier) - 1] = true;
                    $i += $quantifierLen;
                } elseif ($hadInnerQuantifier) {
                    $groupHasQuantifier[count($groupHasQuantifier) - 1] = true;
                }

                continue;
            }

            $quantifierLen = $this->matchRepeatingQuantifierAt($body, $i);
            if ($quantifierLen > 0) {
                $groupHasQuantifier[count($groupHasQuantifier) - 1] = true;
                $i += $quantifierLen;

                continue;
            }

            $i++;
        }
    }

    private function matchRepeatingQuantifierAt(string $body, int $offset): int
    {
        $length = strlen($body);
        if ($offset >= $length) {
            return 0;
        }

        $char = $body[$offset];
        if ($char === '+' || $char === '*') {
            $len = 1;
            if ($offset + 1 < $length && ($body[$offset + 1] === '?' || $body[$offset + 1] === '+')) {
                $len = 2;
            }

            return $len;
        }

        if ($char === '{' && preg_match('/\G\{(\d+)(?:,(\d*))?\}[?+]?/', $body, $matches, 0, $offset) === 1) {
            $min = (int) $matches[1];
            $hasComma = array_key_exists(2, $matches);
            $maxRaw = $matches[2] ?? '';

            if (($hasComma && ($maxRaw === '' || (int) $maxRaw >= 2)) || (! $hasComma && $min >= 2)) {
                return strlen($matches[0]);
            }
        }

        return 0;
    }

    /**
     * @return array<string, int>
     */
    private function extractResponsiveInt(mixed $value, bool $allowFull, int $default, string $path): array
    {
        if (is_int($value)) {
            return ['default' => max(1, min(12, $value))];
        }

        if (is_string($value) && $allowFull && $value === 'full') {
            return ['default' => 12];
        }

        if (is_array($value) && $value !== []) {
            $normalized = [];
            foreach ($value as $breakpoint => $cols) {
                if (! is_string($breakpoint) || ! in_array($breakpoint, self::ALLOWED_BREAKPOINTS, true) || ! is_int($cols)) {
                    throw new InvalidSchemaDefinitionException("Invalid responsive grid value at [{$path}].");
                }

                $normalized[$breakpoint] = max(1, min(12, $cols));
            }

            return $normalized;
        }

        if ($value === null) {
            return ['default' => $default];
        }

        throw new InvalidSchemaDefinitionException("Invalid responsive integer value at [{$path}].");
    }

    private function validateNodeName(string $name, bool $required, string $component, string $path): string
    {
        if ($name === '') {
            if ($required) {
                throw new InvalidSchemaDefinitionException("Schema component [{$component}] at [{$path}] requires a non-empty [name].");
            }

            return '';
        }

        if (in_array(strtolower($name), self::FORBIDDEN_KEYS, true) || str_starts_with($name, '__')) {
            throw new InvalidSchemaDefinitionException("Schema node name [{$name}] at [{$path}] is forbidden.");
        }

        if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]{0,127}\z/', $name) !== 1) {
            throw new InvalidSchemaDefinitionException("Schema node name [{$name}] at [{$path}] contains invalid characters.");
        }

        return $name;
    }

    private function assertSafeKey(string $key, string $path): void
    {
        if (str_starts_with($key, '__') || in_array(strtolower($key), self::FORBIDDEN_KEYS, true)) {
            throw new InvalidSchemaDefinitionException(
                "Forbidden key [{$key}] detected in schema definition at [{$path}].",
                ['path' => $path, 'key' => $key],
            );
        }
    }

    private function assertSafePath(string $candidate, string $path): void
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $candidate) === 1 || trim($candidate) === '') {
            throw new InvalidSchemaDefinitionException("Invalid field path [{$candidate}] at [{$path}].");
        }

        foreach (explode('.', $candidate) as $segment) {
            if ($segment === '' || str_starts_with($segment, '__') || in_array(strtolower($segment), self::FORBIDDEN_KEYS, true)) {
                throw new InvalidSchemaDefinitionException("Forbidden path segment [{$segment}] at [{$path}].");
            }
        }
    }

    private function validatedAllowedRelationship(mixed $value, string $path): ?string
    {
        $relationship = $this->nullableString($value, 'relationship', $path);
        if ($relationship === null) {
            return null;
        }

        if ($relationship === '' || ! in_array($relationship, $this->allowedRelationships, true)) {
            throw new InvalidSchemaDefinitionException(
                "Relationship [{$relationship}] is not allowlisted for database schema definitions at [{$path}].",
                ['path' => $path, 'relationship' => $relationship],
            );
        }

        return $relationship;
    }

    private function validatedAllowedDisk(mixed $value, string $path): ?string
    {
        $disk = $this->nullableString($value, 'disk', $path);
        if ($disk === null) {
            return null;
        }

        if ($disk === '' || ! in_array($disk, $this->allowedDisks, true)) {
            throw new InvalidSchemaDefinitionException(
                "Disk [{$disk}] is not allowlisted for database schema definitions at [{$path}].",
                ['path' => $path, 'disk' => $disk],
            );
        }

        return $disk;
    }

    private function safeDirectory(mixed $value, string $path): ?string
    {
        $directory = $this->nullableString($value, 'directory', $path);
        if ($directory === null) {
            return null;
        }

        if (
            preg_match('/\A[A-Za-z0-9_\/-]+\z/', $directory) !== 1
            || str_starts_with($directory, '/')
            || str_ends_with($directory, '/')
            || str_contains($directory, '//')
        ) {
            throw new InvalidSchemaDefinitionException("Unsafe upload directory [{$directory}] at [{$path}].");
        }

        return $directory;
    }

    private function string(mixed $value, string $key, string $path): string
    {
        if (! is_string($value)) {
            throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must be a string.");
        }

        return $value;
    }

    private function nullableString(mixed $value, string $key, string $path): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->string($value, $key, $path);
    }

    private function bool(mixed $value, string $key, string $path): bool
    {
        if (! is_bool($value)) {
            throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must be a boolean.");
        }

        return $value;
    }

    private function int(mixed $value, string $key, string $path): int
    {
        if (! is_int($value)) {
            throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must be an integer.");
        }

        return $value;
    }

    private function nullableInt(mixed $value, string $key, string $path): ?int
    {
        if ($value === null) {
            return null;
        }

        return $this->int($value, $key, $path);
    }

    private function nullableNumber(mixed $value, string $key, string $path): int|float|null
    {
        if ($value === null) {
            return null;
        }

        if (! is_int($value) && ! is_float($value)) {
            throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must be numeric or null.");
        }

        return $value;
    }

    private function nullableNumberOrString(mixed $value, string $key, string $path): int|float|string|null
    {
        if ($value === null || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must be numeric, string, or null.");
    }

    private function scalarOrNull(mixed $value, string $key, string $path): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must be a scalar or null.");
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value, string $key, string $path): array
    {
        if (is_string($value)) {
            return [$value];
        }

        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must be a list of strings.");
        }

        $result = [];
        foreach ($value as $item) {
            if (! is_string($item)) {
                throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must contain only strings.");
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * @return list<string>|string
     */
    private function stringOrStringList(mixed $value, string $key, string $path): array|string
    {
        if (is_string($value)) {
            return $value;
        }

        return $this->stringList($value, $key, $path);
    }

    /**
     * @return list<int>|null
     */
    private function nullableIntList(mixed $value, string $key, string $path): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must be a list of integers or null.");
        }

        $result = [];
        foreach ($value as $item) {
            if (! is_int($item)) {
                throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must contain only integers.");
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function stringMap(mixed $value, string $key, string $path): array
    {
        if (! is_array($value)) {
            throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must be a map of string messages.");
        }

        $this->assertSafeKeysRecursive($value, "{$path}.{$key}");

        $map = [];
        foreach ($value as $mapKey => $mapValue) {
            if (! is_string($mapKey) || ! is_string($mapValue)) {
                throw new InvalidSchemaDefinitionException("Property [{$key}] at [{$path}] must map strings to strings.");
            }
            $map[$mapKey] = $mapValue;
        }

        return $map;
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function invoke(callable $callback): true
    {
        $callback();

        return true;
    }
}
