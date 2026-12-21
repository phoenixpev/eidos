<?php

declare(strict_types=1);

namespace Eidos\Forms\Caching;

use Eidos\Forms\Support\SchemaHasher;

/**
 * Immutable, static-only compiled schema blueprint safe to cache across users and Octane requests.
 *
 * Never stores user-specific values, canSee/canEdit/whenFeature outcomes, initialValues,
 * contextToken, or hydratedSelected data.
 *
 * @phpstan-type CompiledComputedVariable array{
 *     name: string,
 *     expression: string,
 *     ast: array<string, mixed>,
 *     dependencies: array{fields: list<string>, variables: list<string>},
 * }
 * @phpstan-type CompiledFormulaAst array{
 *     expression: string,
 *     ast: array<string, mixed>,
 *     dependencies: array{fields: list<string>, variables: list<string>},
 * }
 */
final readonly class CompiledSchemaBlueprint
{
    public const BLUEPRINT_VERSION = 1;

    /** @var list<string> */
    private const FORBIDDEN_TOP_LEVEL_KEYS = [
        'initialValues',
        'contextToken',
        'readOnlyValues',
        'availableDrafts',
        'pendingRestore',
        'hydratedSelected',
        'canSee',
        'canEdit',
        'whenFeature',
        'unlessFeature',
        'user',
        'auth',
    ];

    /** @var list<string> */
    private const FORBIDDEN_NODE_KEYS = [
        'initialValues',
        'contextToken',
        'readOnlyValues',
        'availableDrafts',
        'pendingRestore',
        'canSee',
        'canEdit',
        'whenFeature',
        'unlessFeature',
    ];

    public string $structureHash;

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<CompiledComputedVariable>  $computedVariables
     * @param  array<string, CompiledFormulaAst>  $formulaAsts
     * @param  array<string, array<string, mixed>>  $conditionAsts
     */
    public function __construct(
        public array $nodes,
        public array $computedVariables,
        public array $formulaAsts,
        public array $conditionAsts,
        public string $driverFingerprint,
        public string $formClass,
        public string $formKey,
        public int $version,
        public string $locale,
        public string $schemaHash,
        ?string $structureHash = null,
    ) {
        $this->structureHash = $structureHash !== null && $structureHash !== ''
            ? $structureHash
            : SchemaHasher::hashStructure($nodes);
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<CompiledComputedVariable>  $computedVariables
     * @param  array<string, CompiledFormulaAst>  $formulaAsts
     * @param  array<string, array<string, mixed>>  $conditionAsts
     * @param  array<string, mixed>|null  $configOverrides
     */
    public static function computeSchemaHash(
        array $nodes,
        array $computedVariables = [],
        array $formulaAsts = [],
        array $conditionAsts = [],
        ?array $configOverrides = null,
    ): string {
        return SchemaHasher::hashCanonical(
            nodes: $nodes,
            computedVariables: $computedVariables,
            formulaAsts: $formulaAsts,
            conditionAsts: $conditionAsts,
            configOverrides: $configOverrides,
        );
    }

    /**
     * Serialize to a plain array safe for any Laravel cache store without PHP object deserialization.
     *
     * @return array{
     *     blueprintVersion: int,
     *     nodes: list<array<string, mixed>>,
     *     computedVariables: list<CompiledComputedVariable>,
     *     formulaAsts: array<string, CompiledFormulaAst>,
     *     conditionAsts: array<string, array<string, mixed>>,
     *     driverFingerprint: string,
     *     formClass: string,
     *     formKey: string,
     *     version: int,
     *     locale: string,
     *     schemaHash: string,
     *     structureHash: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'blueprintVersion' => self::BLUEPRINT_VERSION,
            'nodes' => $this->nodes,
            'computedVariables' => $this->computedVariables,
            'formulaAsts' => $this->formulaAsts,
            'conditionAsts' => $this->conditionAsts,
            'driverFingerprint' => $this->driverFingerprint,
            'formClass' => $this->formClass,
            'formKey' => $this->formKey,
            'version' => $this->version,
            'locale' => $this->locale,
            'schemaHash' => $this->schemaHash,
            'structureHash' => $this->structureHash,
        ];
    }

    /**
     * Hydrate from a cached array payload, returning null if corrupted, outdated, or tainted with runtime state.
     *
     * @param  array<mixed, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        if (($data['blueprintVersion'] ?? null) !== self::BLUEPRINT_VERSION) {
            return null;
        }

        if (self::hasForbiddenRuntimeData($data)) {
            return null;
        }

        $nodes = $data['nodes'] ?? null;
        $computedVariables = $data['computedVariables'] ?? null;
        $formulaAsts = $data['formulaAsts'] ?? null;
        $conditionAsts = $data['conditionAsts'] ?? null;
        $driverFingerprint = $data['driverFingerprint'] ?? null;
        $formClass = $data['formClass'] ?? null;
        $formKey = $data['formKey'] ?? null;
        $version = $data['version'] ?? null;
        $locale = $data['locale'] ?? null;
        $schemaHash = $data['schemaHash'] ?? null;

        if (
            ! is_array($nodes) || ! array_is_list($nodes)
            || ! is_array($computedVariables) || ! array_is_list($computedVariables)
            || ! is_array($formulaAsts)
            || ! is_array($conditionAsts)
            || ! is_string($driverFingerprint) || $driverFingerprint === ''
            || ! is_string($formClass) || $formClass === ''
            || ! is_string($formKey) || $formKey === ''
            || ! is_int($version) || $version < 1
            || ! is_string($locale)
            || ! is_string($schemaHash) || $schemaHash === ''
        ) {
            return null;
        }

        /** @var list<array<string, mixed>> $validatedNodes */
        $validatedNodes = [];
        foreach ($nodes as $node) {
            $parsedNode = self::parseStringKeyedMap($node);
            if ($parsedNode === null) {
                return null;
            }
            $validatedNodes[] = $parsedNode;
        }

        /** @var list<CompiledComputedVariable> $validatedComputed */
        $validatedComputed = [];
        foreach ($computedVariables as $variable) {
            $parsedVariable = self::parseComputedVariable($variable);
            if ($parsedVariable === null) {
                return null;
            }
            $validatedComputed[] = $parsedVariable;
        }

        /** @var array<string, CompiledFormulaAst> $validatedFormulas */
        $validatedFormulas = [];
        foreach ($formulaAsts as $path => $formula) {
            $parsedFormula = is_string($path) ? self::parseFormulaAst($formula) : null;
            if (! is_string($path) || $parsedFormula === null) {
                return null;
            }
            $validatedFormulas[$path] = $parsedFormula;
        }

        /** @var array<string, array<string, mixed>> $validatedConditions */
        $validatedConditions = [];
        foreach ($conditionAsts as $path => $condition) {
            $parsedCondition = is_string($path) ? self::parseStringKeyedMap($condition) : null;
            if (! is_string($path) || $parsedCondition === null) {
                return null;
            }
            $validatedConditions[$path] = $parsedCondition;
        }

        $structureHash = null;
        if (array_key_exists('structureHash', $data)) {
            if (! is_string($data['structureHash']) || $data['structureHash'] === '') {
                return null;
            }
            $structureHash = $data['structureHash'];
        }

        return new self(
            nodes: $validatedNodes,
            computedVariables: $validatedComputed,
            formulaAsts: $validatedFormulas,
            conditionAsts: $validatedConditions,
            driverFingerprint: $driverFingerprint,
            formClass: $formClass,
            formKey: $formKey,
            version: $version,
            locale: $locale,
            schemaHash: $schemaHash,
            structureHash: $structureHash,
        );
    }

    /**
     * Detect forbidden per-request/user-specific data in a blueprint payload.
     *
     * @param  array<mixed, mixed>  $data
     */
    public static function hasForbiddenRuntimeData(array $data): bool
    {
        foreach (self::FORBIDDEN_TOP_LEVEL_KEYS as $key) {
            if (array_key_exists($key, $data)) {
                return true;
            }
        }

        $nodes = $data['nodes'] ?? null;
        if (is_array($nodes)) {
            return self::nodeTreeContainsForbiddenData($nodes);
        }

        return false;
    }

    /**
     * @param  array<mixed, mixed>  $nodes
     */
    private static function nodeTreeContainsForbiddenData(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            foreach (self::FORBIDDEN_NODE_KEYS as $key) {
                if (array_key_exists($key, $node)) {
                    return true;
                }
            }

            if (array_key_exists('hydratedSelected', $node) && $node['hydratedSelected'] !== [] && $node['hydratedSelected'] !== null) {
                return true;
            }

            $remote = $node['remote'] ?? null;
            if (is_array($remote) && array_key_exists('hydratedSelected', $remote) && $remote['hydratedSelected'] !== [] && $remote['hydratedSelected'] !== null) {
                return true;
            }

            foreach (['children', 'blocks', 'schema', 'pivotSchema'] as $nestedKey) {
                $nested = $node[$nestedKey] ?? null;
                if (is_array($nested) && self::nodeTreeContainsForbiddenData($nested)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function parseStringKeyedMap(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $result = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                return null;
            }
            $result[$key] = $item;
        }

        return $result;
    }

    /**
     * @return CompiledComputedVariable|null
     */
    private static function parseComputedVariable(mixed $entry): ?array
    {
        if (! is_array($entry)) {
            return null;
        }

        $name = $entry['name'] ?? null;
        if (! is_string($name)) {
            return null;
        }

        $formula = self::parseFormulaAst($entry);
        if ($formula === null) {
            return null;
        }

        return [
            'name' => $name,
            'expression' => $formula['expression'],
            'ast' => $formula['ast'],
            'dependencies' => $formula['dependencies'],
        ];
    }

    /**
     * @return CompiledFormulaAst|null
     */
    private static function parseFormulaAst(mixed $entry): ?array
    {
        if (! is_array($entry)) {
            return null;
        }

        $expression = $entry['expression'] ?? null;
        $ast = self::parseStringKeyedMap($entry['ast'] ?? null);
        $dependencies = $entry['dependencies'] ?? null;

        if (! is_string($expression) || $ast === null || ! is_array($dependencies)) {
            return null;
        }

        $rawFields = $dependencies['fields'] ?? null;
        $rawVariables = $dependencies['variables'] ?? null;

        if (! is_array($rawFields) || ! array_is_list($rawFields) || ! is_array($rawVariables) || ! array_is_list($rawVariables)) {
            return null;
        }

        $fields = [];
        foreach ($rawFields as $field) {
            if (! is_string($field)) {
                return null;
            }
            $fields[] = $field;
        }

        $variables = [];
        foreach ($rawVariables as $variable) {
            if (! is_string($variable)) {
                return null;
            }
            $variables[] = $variable;
        }

        return [
            'expression' => $expression,
            'ast' => $ast,
            'dependencies' => [
                'fields' => $fields,
                'variables' => $variables,
            ],
        ];
    }
}
