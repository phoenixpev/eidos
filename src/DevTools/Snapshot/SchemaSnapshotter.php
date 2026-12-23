<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Snapshot;

use Closure;
use Eidos\Forms\Actions\AbstractAction;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\SchemaSnapshotterContract;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\Calculated;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Logic\ServerConditionDefinition;
use Eidos\Forms\Support\SchemaHasher;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use ReflectionObject;
use Throwable;

/**
 * Compiles a form's static schema layer WITHOUT executing authorization closures,
 * default closures, option providers, lookup providers, or DB-merged schemas.
 */
final class SchemaSnapshotter implements SchemaSnapshotterContract
{
    private const GENERATOR_NAME = 'eidos/laravel-forms';

    public function __construct(
        private readonly Container $container,
        private readonly SnapshotNormalizer $normalizer = new SnapshotNormalizer,
        private readonly FormulaParser $formulaParser = new FormulaParser,
    ) {}

    /**
     * @return array{
     *     formKey: string,
     *     formClass: class-string<AbstractForm>,
     *     variant: string,
     *     version: int,
     *     schemaHash: string,
     *     content: array<string, mixed>,
     *     meta: array<string, mixed>,
     * }
     */
    public function snapshot(AbstractForm $form, string $variant = 'default'): array
    {
        return $this->snapshotObject($form, $variant)->toContractArray();
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     * @return array<string, array{
     *     formKey: string,
     *     formClass: class-string<AbstractForm>,
     *     variant: string,
     *     version: int,
     *     schemaHash: string,
     *     content: array<string, mixed>,
     *     meta: array<string, mixed>,
     * }>
     */
    public function snapshotAllVariants(string $formClass): array
    {
        $result = [];
        foreach ($this->snapshotAllVariantObjects($formClass) as $variant => $snapshot) {
            $result[$variant] = $snapshot->toContractArray();
        }

        return $result;
    }

    public function snapshotObject(AbstractForm $form, string $variant = 'default'): SchemaSnapshot
    {
        $locale = $this->resolveLocale();
        $previousLocale = null;
        $translator = $this->container->bound('translator') ? $this->container->make('translator') : null;
        if ($translator !== null && method_exists($translator, 'getLocale') && method_exists($translator, 'setLocale')) {
            $current = $translator->getLocale();
            if (is_string($current) && $current !== $locale) {
                $previousLocale = $current;
                $translator->setLocale($locale);
            }
        }

        try {
            $config = $form->getConfig();
            $nodes = $form->resolvedSchema();

            /** @var array<string, array<string, mixed>> $fields */
            $fields = [];
            /** @var list<array<string, mixed>> $tree */
            $tree = [];
            /** @var list<array<string, mixed>> $staticNodesForHash */
            $staticNodesForHash = [];
            /** @var array<string, array<string, mixed>> $formulaAsts */
            $formulaAsts = [];
            /** @var array<string, array<string, mixed>> $conditionAsts */
            $conditionAsts = [];

            $this->walkNodes(
                nodes: $nodes,
                prefix: '',
                parent: null,
                fields: $fields,
                tree: $tree,
                staticNodesForHash: $staticNodesForHash,
                formulaAsts: $formulaAsts,
                conditionAsts: $conditionAsts,
            );

            ksort($fields, SORT_STRING);

            $rawComputed = $config->getComputedVariables();
            /** @var array<string, string> $computedVariables */
            $computedVariables = [];
            /** @var list<array<string, mixed>> $computedForHash */
            $computedForHash = [];
            foreach ($rawComputed as $name => $expression) {
                $computedVariables[$name] = $expression;
                $hashEntry = ['name' => $name, 'expression' => $expression];
                $parsedAst = $this->tryParseFormula($expression);
                if ($parsedAst !== null) {
                    $hashEntry['ast'] = $parsedAst['ast'];
                    $hashEntry['dependencies'] = $parsedAst['dependencies'];
                }
                $computedForHash[] = $hashEntry;
            }
            ksort($computedVariables, SORT_STRING);
            usort($computedForHash, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

            $actions = [];
            foreach ($form->actions()->getActions() as $action) {
                $actions[] = $this->snapshotAction($action);
            }

            $dynamicContainers = [];
            foreach ($config->getMergedSchemas() as $mergeEntry) {
                if (is_array($mergeEntry) && is_string($mergeEntry['container'] ?? null) && $mergeEntry['container'] !== '') {
                    $dynamicContainers[] = $mergeEntry['container'];
                } elseif (is_string($mergeEntry) && $mergeEntry !== '') {
                    $dynamicContainers[] = $mergeEntry;
                }
            }
            $dynamicContainers = array_values(array_unique($dynamicContainers));
            sort($dynamicContainers);

            $schemaHash = SchemaHasher::hashCanonical(
                nodes: $staticNodesForHash,
                computedVariables: $computedForHash,
                formulaAsts: $formulaAsts,
                conditionAsts: $conditionAsts,
            );

            $middleware = $form->getEffectiveMiddleware();
            sort($middleware);

            $content = $this->normalizer->sortKeysRecursive([
                'actions' => $actions,
                'computedVariables' => $computedVariables,
                'dynamicContainers' => $dynamicContainers,
                'fields' => $fields,
                'mode' => $config->getMode()->value,
                'tree' => $tree,
            ]);

            $meta = [
                'generator' => self::GENERATOR_NAME,
                'locale' => $locale,
                'middleware' => $middleware,
            ];

            $profile = $form->profile();
            if ($profile !== null) {
                $meta['profile'] = is_string($profile) ? $profile : $profile::class;
            }

            return new SchemaSnapshot(
                formKey: $form->id(),
                formClass: $form::class,
                variant: $variant,
                version: $form->version(),
                schemaHash: $schemaHash,
                content: $content,
                meta: $meta,
            );
        } finally {
            if ($translator !== null && $previousLocale !== null && method_exists($translator, 'setLocale')) {
                $translator->setLocale($previousLocale);
            }
        }
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     * @return array<string, SchemaSnapshot>
     */
    public function snapshotAllVariantObjects(string $formClass): array
    {
        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            throw new InvalidArgumentException("Form class [{$formClass}] must extend ".AbstractForm::class.'.');
        }

        $variants = null;
        if (method_exists($formClass, 'snapshotVariants')) {
            $declared = $formClass::snapshotVariants();
            if (is_array($declared) && $declared !== []) {
                $variants = $declared;
            }
        }

        if ($variants === null) {
            $instance = $this->resolveFormInstance($formClass);

            return ['default' => $this->snapshotObject($instance, 'default')];
        }

        /** @var array<string, SchemaSnapshot> $snapshots */
        $snapshots = [];
        foreach ($variants as $variantName => $factory) {
            if (! is_string($variantName) || $variantName === '') {
                throw new InvalidArgumentException("Snapshot variant name on [{$formClass}] must be a non-empty string.");
            }
            if (! $factory instanceof Closure) {
                throw new InvalidArgumentException("Snapshot variant [{$variantName}] on [{$formClass}] must be a Closure.");
            }

            $base = $this->resolveFormInstance($formClass);
            $configured = $factory($base);
            if (! $configured instanceof AbstractForm) {
                throw new InvalidArgumentException("Snapshot variant [{$variantName}] on [{$formClass}] must return an AbstractForm instance.");
            }

            $snapshots[$variantName] = $this->snapshotObject($configured, $variantName);
        }

        ksort($snapshots, SORT_STRING);

        return $snapshots;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, array<string, mixed>>  $fields
     * @param  list<array<string, mixed>>  $tree
     * @param  list<array<string, mixed>>  $staticNodesForHash
     * @param  array<string, array<string, mixed>>  $formulaAsts
     * @param  array<string, array<string, mixed>>  $conditionAsts
     */
    private function walkNodes(
        array $nodes,
        string $prefix,
        ?string $parent,
        array &$fields,
        array &$tree,
        array &$staticNodesForHash,
        array &$formulaAsts,
        array &$conditionAsts,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $name = $node->getName();
                $component = $node instanceof AbstractContainer ? $node->getComponent() : 'container';
                $isRepeater = $node instanceof Repeater;
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;

                $containerPath = match (true) {
                    $groupPrefix !== null && $groupPrefix !== '' => $this->joinPath($prefix, $groupPrefix),
                    $name !== '' => $this->joinPath($prefix, $name),
                    default => $prefix,
                };

                $conditions = $node instanceof AbstractContainer ? $this->extractConditions($node) : [];
                if ($conditions !== [] && $containerPath !== '') {
                    $conditionAsts['container:'.$containerPath] = $conditions;
                }

                $childPrefix = match (true) {
                    $isRepeater => $containerPath.'.*',
                    $node instanceof Group && $groupPrefix !== null && $groupPrefix !== '' => $containerPath,
                    default => $prefix,
                };

                /** @var list<array<string, mixed>> $childTree */
                $childTree = [];
                /** @var list<array<string, mixed>> $childHashNodes */
                $childHashNodes = [];

                if ($node instanceof BlockBuilder) {
                    $blockPrefix = $containerPath;
                    $dataKey = $node->getDataKey() !== '' ? $node->getDataKey() : 'data';
                    foreach ($node->getBlocks() as $block) {
                        /** @var list<array<string, mixed>> $blockTree */
                        $blockTree = [];
                        /** @var list<array<string, mixed>> $blockHashNodes */
                        $blockHashNodes = [];
                        $blockPath = $this->joinPath($this->joinPath($blockPrefix, $block->getType()), $dataKey);

                        $this->walkNodes(
                            nodes: $block->getSchema(),
                            prefix: $blockPath,
                            parent: $name !== '' ? $name : $parent,
                            fields: $fields,
                            tree: $blockTree,
                            staticNodesForHash: $blockHashNodes,
                            formulaAsts: $formulaAsts,
                            conditionAsts: $conditionAsts,
                        );

                        $childTree[] = [
                            'type' => 'block',
                            'name' => $block->getType(),
                            'children' => $blockTree,
                        ];
                        foreach ($blockHashNodes as $blockHashNode) {
                            $childHashNodes[] = $blockHashNode;
                        }
                    }
                } else {
                    $childNodes = $node->getChildren();
                    if ($node instanceof Repeater) {
                        $childNodes = [...$childNodes, ...$node->getPivotSchema()];
                    }

                    $this->walkNodes(
                        nodes: $childNodes,
                        prefix: $childPrefix,
                        parent: $name !== '' ? $name : $parent,
                        fields: $fields,
                        tree: $childTree,
                        staticNodesForHash: $childHashNodes,
                        formulaAsts: $formulaAsts,
                        conditionAsts: $conditionAsts,
                    );
                }

                $treeEntry = [
                    'type' => $component,
                    'name' => $name,
                    'children' => $childTree,
                ];
                if ($conditions !== []) {
                    $treeEntry['conditions'] = $conditions;
                }
                if ($node instanceof AbstractContainer) {
                    $treeEntry['authorization'] = $this->extractAuthorization($node);
                    $label = $node->getLabel();
                    if ($label !== null && $label !== '') {
                        $treeEntry['label'] = $label;
                    }
                }

                $tree[] = $treeEntry;
                $staticNodesForHash[] = [
                    'nodeType' => 'container',
                    'component' => $component,
                    'name' => $name,
                    'path' => $containerPath,
                    'children' => $childHashNodes,
                ];

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $explicitPath = $node->getPath();
            $name = $node->getName();
            $segment = $explicitPath !== '' ? $explicitPath : $name;
            $path = $this->joinPath($prefix, $segment);

            if ($node instanceof DateRangePicker && $node->getMappedKeys() !== null) {
                $mappedKeys = $node->getMappedKeys();
            } else {
                $mappedKeys = null;
            }

            $fieldSnapshot = $this->snapshotField($node, $path, $parent, $mappedKeys);
            $fields[$path] = $fieldSnapshot;
            $tree[] = ['type' => 'field', 'name' => $path];

            if (is_array($fieldSnapshot['conditions']) && $fieldSnapshot['conditions'] !== []) {
                $conditionAsts[$path] = $fieldSnapshot['conditions'];
            }

            if (isset($fieldSnapshot['formula']) && is_string($fieldSnapshot['formula'])) {
                $parsed = $this->tryParseFormula($fieldSnapshot['formula']);
                if ($parsed !== null) {
                    $formulaAsts[$path] = [
                        'expression' => $fieldSnapshot['formula'],
                        'ast' => $parsed['ast'],
                        'dependencies' => $parsed['dependencies'],
                    ];
                }
            }

            $staticNodesForHash[] = [
                'nodeType' => 'field',
                'component' => $node->getComponent(),
                'name' => $name,
                'path' => $path,
                'rules' => $fieldSnapshot['rules'],
            ];
        }
    }

    /**
     * @param  array{start: string, end: string}|null  $mappedKeys
     * @return array<string, mixed>
     */
    private function snapshotField(FieldContract $field, string $path, ?string $parent, ?array $mappedKeys): array
    {
        $isAbstract = $field instanceof AbstractField;
        $encrypted = $field->isEncrypted();
        $redacted = $field->isRedacted();
        $sensitive = $field->isSensitive();
        $isPassword = $field instanceof PasswordInput || $field->getComponent() === 'password';
        $shouldRedactDefault = $encrypted || $redacted || $sensitive || $isPassword;

        $label = $isAbstract ? $field->getLabel() : $field->getName();
        $hint = $isAbstract ? $field->getHint() : null;
        $placeholder = $isAbstract ? $field->getPlaceholder() : null;

        $rawRules = $isAbstract ? $this->readProperty($field, 'rules') : [];
        $isRequired = $isAbstract && ($this->readProperty($field, 'required') === true);
        $rules = [];
        if ($isRequired) {
            $rules[] = 'required';
        }
        if (is_array($rawRules)) {
            foreach ($rawRules as $rule) {
                $normalizedRule = $this->normalizer->normalizeRule($rule);
                if (! ($isRequired && $normalizedRule === 'required')) {
                    $rules[] = $normalizedRule;
                }
            }
        }

        $conditions = $isAbstract ? $this->extractConditions($field) : [];

        $options = null;
        $dependsOn = [];
        if ($field instanceof AbstractOptionField) {
            $provider = $field->getOptionProvider();
            if ($provider !== null) {
                $providerClass = $provider instanceof OptionProviderContract ? $provider::class : $provider;
                $options = ['provider' => $providerClass];
            } else {
                $staticOptions = [];
                foreach ($field->getOptions() as $item) {
                    if ($item instanceof OptionItem) {
                        $staticOptions[] = $item->value;
                    }
                }
                $options = ['static' => $staticOptions];
            }

            $dependsOn = array_values($field->getDependsOn());
            sort($dependsOn);
        }

        $piiKeys = [];
        $retention = null;
        if ($isAbstract) {
            foreach ($field->getPiiCategories() as $category) {
                $piiKeys[] = $category->key();
            }
            sort($piiKeys);
            $retention = $field->getRetentionPolicy()?->describe();
        }

        $cast = $field->getCast();
        $castName = $cast !== null ? $cast::class : null;

        $default = null;
        if ($isAbstract && $field->hasDefault()) {
            $default = $this->normalizer->normalizeValue($field->getDefault(), $shouldRedactDefault);
        }

        $lookup = null;
        if ($isAbstract) {
            $rawLookup = $field->getLookup();
            if ($rawLookup !== null) {
                $provider = $rawLookup['provider'];
                $lookup = [
                    'dependsOn' => array_values($rawLookup['dependsOn']),
                    'mapsTo' => array_values($rawLookup['mapsTo']),
                    'provider' => is_object($provider) ? $provider::class : $provider,
                    'trigger' => $rawLookup['trigger']->value,
                ];
            }
        }

        $serverConditions = [];
        if ($isAbstract) {
            foreach ($field->getServerConditions() as $definition) {
                if ($definition instanceof ServerConditionDefinition) {
                    $serverConditions[] = [
                        'dependsOn' => array_values($definition->dependsOn),
                        'key' => $definition->key,
                    ];
                }
            }
        }

        $defaultFrom = null;
        if ($isAbstract && $field->getDefaultFrom() !== null) {
            $defaultFrom = $this->normalizer->normalizeValue($field->getDefaultFrom(), false);
        }

        $formula = $isAbstract ? $field->getFormula() : null;
        $saved = $isAbstract
            ? ($field instanceof Calculated ? $field->isSaved() : $field->isDehydrated())
            : true;

        $storeInMinorUnits = false;
        if (method_exists($field, 'storesInMinorUnits')) {
            $storeInMinorUnits = (bool) $field->storesInMinorUnits();
        } else {
            $rawMinor = $this->readProperty($field, 'storeInMinorUnits');
            if (is_bool($rawMinor)) {
                $storeInMinorUnits = $rawMinor;
            }
        }

        $multiple = $field instanceof MultiSelect
            || $field instanceof CheckboxGroup
            || $field instanceof TagInput
            || (method_exists($field, 'isMultiple') && (bool) $field->isMultiple());

        $countFrom = $this->readProperty($field, 'countFrom');
        $normalizedCountFrom = is_string($countFrom) || is_array($countFrom)
            ? $this->normalizer->normalizeValue($countFrom, false)
            : null;

        $snapshot = [
            'aliasFrom' => array_values($field->getAliases()),
            'authorization' => $isAbstract ? $this->extractAuthorization($field) : [
                'canEdit' => null,
                'canSee' => null,
                'feature' => null,
            ],
            'cast' => $castName,
            'class' => $field::class,
            'clearWhenHidden' => $field->getClearWhenHidden()->value,
            'component' => $field->getComponent(),
            'conditions' => $conditions,
            'default' => $default,
            'dependsOn' => $dependsOn,
            'deprecated' => $isAbstract ? $field->getDeprecated() : null,
            'hint' => $hint,
            'label' => $label,
            'multiple' => $multiple,
            'options' => $options,
            'parent' => $parent,
            'placeholder' => $placeholder,
            'requiredWhen' => $conditions['required'] ?? null,
            'rules' => $rules,
            'saved' => $saved,
            'security' => [
                'encrypted' => $encrypted,
                'excludeFromAutosave' => $field->isExcludedFromAutosave(),
                'excludeFromDrafts' => $field->isExcludedFromDrafts(),
                'pii' => $piiKeys === [] ? null : $piiKeys,
                'redacted' => $redacted,
                'retention' => $retention,
                'sensitive' => $sensitive,
            ],
        ];

        if ($formula !== null) {
            $snapshot['formula'] = $formula;
        }
        if ($defaultFrom !== null) {
            $snapshot['defaultFrom'] = $defaultFrom;
        }
        if ($lookup !== null) {
            $snapshot['lookup'] = $lookup;
        }
        if ($serverConditions !== []) {
            $snapshot['serverConditions'] = $serverConditions;
        }
        if ($storeInMinorUnits) {
            $snapshot['storeInMinorUnits'] = true;
        }
        if ($mappedKeys !== null) {
            $snapshot['mappedKeys'] = $mappedKeys;
        }
        if ($normalizedCountFrom !== null) {
            $snapshot['countFrom'] = $normalizedCountFrom;
        }

        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractConditions(object $node): array
    {
        $conditions = [];
        foreach (['visible', 'hidden', 'disabled', 'readonly', 'required', 'fetch'] as $key) {
            $raw = $this->readProperty($node, $key.'Condition');
            if ($raw === null) {
                continue;
            }

            if ($raw instanceof Condition) {
                $conditions[$key] = $raw->toCanonicalArray();
            } elseif ($raw instanceof Closure) {
                $conditions[$key] = ['$dynamic' => 'closure'];
            } elseif (is_bool($raw)) {
                $conditions[$key] = $raw;
            }
        }

        $overrides = $this->readProperty($node, 'overrides');
        if (is_array($overrides) && $overrides !== []) {
            $normalizedOverrides = [];
            foreach ($overrides as $entry) {
                if (! is_array($entry) || ! ($entry['when'] ?? null) instanceof Condition) {
                    continue;
                }
                $normalizedOverrides[] = [
                    'when' => $entry['when']->toCanonicalArray(),
                ];
            }
            if ($normalizedOverrides !== []) {
                $conditions['override'] = $normalizedOverrides;
            }
        }

        return $conditions;
    }

    /**
     * Describe authorization rules without EVER invoking closures.
     *
     * @return array{canSee: mixed, canEdit: mixed, feature: mixed}
     */
    private function extractAuthorization(object $node): array
    {
        $canSee = $this->readProperty($node, 'canSeeRule');
        $canEdit = $this->readProperty($node, 'canEditRule');
        $feature = $this->readProperty($node, 'featureFlag');

        return [
            'canEdit' => $this->describeAuthRule($canEdit),
            'canSee' => $this->describeAuthRule($canSee),
            'feature' => $feature,
        ];
    }

    private function describeAuthRule(mixed $rule): mixed
    {
        if ($rule === null || $rule === true) {
            return null;
        }

        if ($rule === false) {
            return false;
        }

        if ($rule instanceof Closure) {
            return ['$dynamic' => 'closure'];
        }

        if (is_string($rule)) {
            return $rule;
        }

        return ['$dynamic' => get_debug_type($rule)];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotAction(AbstractAction $action): array
    {
        $name = method_exists($action, 'getName') ? (string) $action->getName() : $action::class;
        $type = method_exists($action, 'getType') ? (string) $action->getType() : $action::class;

        return [
            'name' => $name,
            'type' => $type,
        ];
    }

    /**
     * @return array{ast: array<string, mixed>, dependencies: array{fields: list<string>, variables: list<string>}}|null
     */
    private function tryParseFormula(string $expression): ?array
    {
        try {
            $ast = $this->formulaParser->parse($expression);
        } catch (FormulaException) {
            try {
                $ast = $this->formulaParser->parseV2($expression);
            } catch (FormulaException) {
                return null;
            }
        }

        return [
            'ast' => $ast->toArray(),
            'dependencies' => $ast->getDependencies(),
        ];
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     */
    private function resolveFormInstance(string $formClass): AbstractForm
    {
        try {
            $instance = $this->container->make($formClass);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException("form.unresolvable: Unable to resolve [{$formClass}]: {$exception->getMessage()}", previous: $exception);
        }

        if (! $instance instanceof AbstractForm) {
            throw new InvalidArgumentException("form.unresolvable: [{$formClass}] did not resolve to an AbstractForm instance.");
        }

        return $instance;
    }

    private function resolveLocale(): string
    {
        if (! $this->container->bound('config')) {
            return 'en';
        }

        $config = $this->container->make('config');
        $locale = $config->get('form-builder.dev_tooling.snapshots.locale');
        if (is_string($locale) && trim($locale) !== '') {
            return trim($locale);
        }

        $fallback = $config->get('app.fallback_locale', 'en');

        return is_string($fallback) && trim($fallback) !== '' ? trim($fallback) : 'en';
    }

    private function readProperty(object $target, string $property): mixed
    {
        $reflection = new ReflectionObject($target);
        while ($reflection !== false) {
            if ($reflection->hasProperty($property)) {
                $prop = $reflection->getProperty($property);

                return $prop->isInitialized($target) ? $prop->getValue($target) : null;
            }

            $reflection = $reflection->getParentClass();
        }

        return null;
    }

    private function joinPath(string $prefix, string $segment): string
    {
        if ($prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return $prefix.'.'.$segment;
    }
}
