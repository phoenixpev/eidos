<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Engine\DependencyGraphCompiler;
use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Exceptions\ConditionCycleException;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Formulas\FormulaAst;
use Eidos\Forms\Formulas\FormulaParser;
use stdClass;

/**
 * Pure static E10 logic diagnostics invoked by FormLinter (no DB/HTTP/closure execution).
 */
final class LogicLinter
{
    public function __construct(
        private readonly FormulaParser $formulaParser = new FormulaParser,
        private readonly DependencyGraphCompiler $graphCompiler = new DependencyGraphCompiler,
    ) {}

    /**
     * Lint E10 logic constructs and return diagnostics matching FormLinter's shape.
     *
     * @param  array<string, array{minItems: int|null}>  $repeaters  Template repeater path => metadata.
     * @param  array<string, Condition>  $requiredConditions  Field path => requiredWhen Condition.
     * @param  array<string, Condition>  $visibleConditions  Field path => visibleWhen Condition.
     * @param  array<string, string>  $formulas  Field path => formula expression (client-evaluated).
     * @param  array<string, bool>  $formulaServerOnly  Field path => whether formula is marked serverOnly.
     * @param  array<string, true>  $knownReferences  Declared field paths and `$context.*`/`$user.*` names.
     * @param  list<string>  $contextKeys  Keys declared in `contextVariables()`.
     * @param  list<string>  $userKeys  Keys declared in `exposeUser()`.
     * @param  list<string>  $hiddenUserAttributes  User model `$hidden` attributes.
     * @param  array<string, ServerConditionDefinition>  $serverConditions
     * @param  array<string, LookupTable>  $lookupTables
     * @param  list<string>  $redactedRegexFields  Paths of redacted() fields that carry a regex rule.
     * @param  list<string>  $requiredClientFunctions  Names from `logic.formulas.client_functions`.
     * @return list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>
     */
    public function lint(
        array $repeaters = [],
        array $requiredConditions = [],
        array $visibleConditions = [],
        array $formulas = [],
        array $formulaServerOnly = [],
        array $knownReferences = [],
        array $contextKeys = [],
        array $userKeys = [],
        array $hiddenUserAttributes = [],
        array $serverConditions = [],
        bool $isGuestReachable = false,
        array $lookupTables = [],
        array $redactedRegexFields = [],
        array $requiredClientFunctions = [],
        ?FunctionRegistry $registry = null,
    ): array {
        $diagnostics = [];
        $resolvedRegistry = $registry ?? new FunctionRegistry;

        // 1. Quantifier checks: E_NOT_REPEATER & W_VACUOUS_ALL (Approved Default #5).
        foreach ($visibleConditions as $path => $cond) {
            $this->lintConditionQuantifiers($cond, $path, $repeaters, isRequired: false, diagnostics: $diagnostics);
        }
        foreach ($requiredConditions as $path => $cond) {
            $this->lintConditionQuantifiers($cond, $path, $repeaters, isRequired: true, diagnostics: $diagnostics);
        }

        // 2. Context & user variable sensitivity / $hidden checks.
        foreach ($contextKeys as $key) {
            if (preg_match(ContextVariableResolver::SENSITIVE_KEY_PATTERN, $key) === 1) {
                $diagnostics[] = $this->diagnostic(
                    'W_SENSITIVE_VARIABLE',
                    'warning',
                    '$context.'.$key,
                    "Context variable [\$context.{$key}] name suggests sensitive data; variables are exposed in client schema.",
                );
            }
        }
        foreach ($userKeys as $key) {
            if (preg_match(ContextVariableResolver::SENSITIVE_KEY_PATTERN, $key) === 1) {
                $diagnostics[] = $this->diagnostic(
                    'W_SENSITIVE_VARIABLE',
                    'warning',
                    '$user.'.$key,
                    "User variable [\$user.{$key}] name suggests sensitive data; variables are exposed in client schema.",
                );
            }
            if (in_array($key, $hiddenUserAttributes, true)) {
                $diagnostics[] = $this->diagnostic(
                    'E_SENSITIVE_SOURCE',
                    'error',
                    '$user.'.$key,
                    "User attribute [{$key}] is listed in \$hidden and cannot be exposed.",
                );
            }
        }

        // 3. Server condition checks: W_SERVER_CONDITION_GUEST (Approved Default #5) & E_SERVER_CHAIN.
        if ($serverConditions !== [] && $isGuestReachable) {
            foreach ($serverConditions as $key => $def) {
                $diagnostics[] = $this->diagnostic(
                    'W_SERVER_CONDITION_GUEST',
                    'warning',
                    $def->targetPath ?? $key,
                    "Server condition [{$key}] is reachable by guests; avoid exposing sensitive existence oracles and consider bot detection.",
                );
            }
        }

        $serverTargets = [];
        foreach ($serverConditions as $key => $def) {
            if ($def->targetPath !== null && $def->targetPath !== '') {
                $serverTargets[$def->targetPath] = $key;
            }
        }
        foreach ($serverConditions as $key => $def) {
            foreach ($def->dependsOn as $dep) {
                if (isset($serverTargets[$dep])) {
                    $diagnostics[] = $this->diagnostic(
                        'E_SERVER_CHAIN',
                        'error',
                        $def->targetPath ?? $key,
                        "Server condition [{$key}] depends on [{$dep}], which is governed by server condition [{$serverTargets[$dep]}].",
                    );
                }
            }
        }

        // 4. Formula checks: E_SERVER_ONLY, E_UNKNOWN_TABLE, E_FORMAT, W_HYPHEN_SUBTRACTION.
        $graphDeps = [];
        foreach ($visibleConditions as $path => $cond) {
            $graphDeps[$path] = [...($graphDeps[$path] ?? []), ...$cond->getDependencies()];
        }

        foreach ($formulas as $path => $expression) {
            $isServerOnly = $formulaServerOnly[$path] ?? false;
            try {
                $ast = $this->formulaParser->parseV2(
                    expression: $expression,
                    registry: $resolvedRegistry,
                    allowServerOnly: $isServerOnly,
                    lookupTables: $lookupTables,
                    inRowScope: str_contains($path, '.*.'),
                    knownReferences: null,
                );
                $deps = $ast->getDependencies();
                $graphDeps[$path] = [...($graphDeps[$path] ?? []), ...$deps['fields']];

                if ($knownReferences !== []) {
                    $this->checkHyphenSubtraction($ast, $path, $knownReferences, $diagnostics);
                    $this->checkUnknownReferences($deps, $path, $knownReferences, $diagnostics);
                }
            } catch (FormulaException $e) {
                $rule = $e->parityErrorCode ?? 'E_PARSE';
                $diagnostics[] = $this->diagnostic($rule, 'error', $path, $e->getMessage());
            }
        }

        // 5. Dependency cycle check (ConditionCycleException).
        if ($graphDeps !== []) {
            try {
                $this->graphCompiler->compile($graphDeps);
            } catch (ConditionCycleException $e) {
                $diagnostics[] = $this->diagnostic(
                    'E_CONDITION_CYCLE',
                    'error',
                    $e->cycle[0] ?? null,
                    $e->getMessage(),
                    ['cycle' => $e->cycle],
                );
            }
        }

        // 6. Redacted fields carrying regex rules (W_PATTERN_ON_SENSITIVE).
        foreach ($redactedRegexFields as $path) {
            $diagnostics[] = $this->diagnostic(
                'W_PATTERN_ON_SENSITIVE',
                'warning',
                $path,
                "Field [{$path}] is redacted() but exposes a regex rule to clients via native pattern attribute.",
            );
        }

        // 7. Required client custom formula functions registered in PHP.
        foreach ($requiredClientFunctions as $fnName) {
            if (! $resolvedRegistry->has($fnName) || $resolvedRegistry->isServerOnly($fnName)) {
                $diagnostics[] = $this->diagnostic(
                    'E_CLIENT_FUNCTION_MISSING',
                    'error',
                    null,
                    "Client formula function [{$fnName}] declared in logic.formulas.client_functions is missing from FunctionRegistry.",
                );
            }
        }

        return $diagnostics;
    }

    /**
     * @param  array<string, array{minItems: int|null}>  $repeaters
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintConditionQuantifiers(
        Condition $condition,
        string $nodePath,
        array $repeaters,
        bool $isRequired,
        array &$diagnostics,
    ): void {
        if ($condition->combinator === 'and' || $condition->combinator === 'or' || $condition->combinator === 'not') {
            foreach ($condition->children as $child) {
                $this->lintConditionQuantifiers($child, $nodePath, $repeaters, $isRequired, $diagnostics);
            }

            return;
        }

        if (in_array($condition->combinator, Engine::QUANTIFIER_OPS, true)) {
            $target = $condition->field ?? '';
            if (! array_key_exists($target, $repeaters)) {
                $diagnostics[] = $this->diagnostic(
                    'E_NOT_REPEATER',
                    'error',
                    $nodePath,
                    "Quantifier [{$condition->combinator}] targets [{$target}], which is not a repeater field.",
                );
            } elseif ($isRequired && $condition->combinator === 'all' && ($repeaters[$target]['minItems'] ?? 0) === 0) {
                $diagnostics[] = $this->diagnostic(
                    'W_VACUOUS_ALL',
                    'warning',
                    $nodePath,
                    "Quantifier [all] on [{$target}] (minItems=0) is vacuously true when the repeater is empty.",
                );
            }

            if ($condition->where !== null) {
                $this->lintConditionQuantifiers($condition->where, $nodePath, $repeaters, $isRequired, $diagnostics);
            }
        }
    }

    /**
     * Warn when `a - b` has both operands as unknown references (likely hyphenated field name `a-b`).
     *
     * @param  array<string, true>  $knownReferences
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function checkHyphenSubtraction(
        FormulaAst $node,
        string $fieldPath,
        array $knownReferences,
        array &$diagnostics,
    ): void {
        if ($node->type === 'binary') {
            if (
                $node->op === '-'
                && $node->left?->type === 'ref'
                && $node->right?->type === 'ref'
                && $node->left->path !== null
                && $node->right->path !== null
            ) {
                $leftUnknown = ! isset($knownReferences[$node->left->path]);
                $rightUnknown = ! isset($knownReferences[$node->right->path]);
                if ($leftUnknown && $rightUnknown) {
                    $diagnostics[] = $this->diagnostic(
                        'W_HYPHEN_SUBTRACTION',
                        'warning',
                        $fieldPath,
                        "Expression subtracts two unknown references ({$node->left->path}-{$node->right->path}); use field(\"{$node->left->path}-{$node->right->path}\") for hyphenated field names.",
                    );
                }
            }

            if ($node->left !== null) {
                $this->checkHyphenSubtraction($node->left, $fieldPath, $knownReferences, $diagnostics);
            }
            if ($node->right !== null) {
                $this->checkHyphenSubtraction($node->right, $fieldPath, $knownReferences, $diagnostics);
            }
        } elseif ($node->type === 'unary' && $node->arg !== null) {
            $this->checkHyphenSubtraction($node->arg, $fieldPath, $knownReferences, $diagnostics);
        } elseif ($node->type === 'call') {
            foreach ($node->args as $arg) {
                $this->checkHyphenSubtraction($arg, $fieldPath, $knownReferences, $diagnostics);
            }
        }
    }

    /**
     * Report E_UNKNOWN_REFERENCE diagnostics after W_HYPHEN_SUBTRACTION has run on the parsed AST.
     *
     * @param  array{fields: list<string>, variables: list<string>}  $deps
     * @param  array<string, true>  $knownReferences
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function checkUnknownReferences(
        array $deps,
        string $fieldPath,
        array $knownReferences,
        array &$diagnostics,
    ): void {
        foreach ($deps['variables'] as $name) {
            if ($name === 'index' || $name === 'user.authenticated') {
                continue;
            }

            $ns = explode('.', $name, 2)[0];
            if (($ns === 'context' || $ns === 'user') && ! isset($knownReferences['$'.$name])) {
                $diagnostics[] = $this->diagnostic(
                    'E_UNKNOWN_REFERENCE',
                    'error',
                    $fieldPath,
                    FormulaException::unknownReference('$'.$name)->getMessage(),
                );
            }
        }

        foreach ($deps['fields'] as $ref) {
            if ($ref === '$index' || str_starts_with($ref, '$.') || str_starts_with($ref, '../') || str_contains($ref, '*')) {
                continue;
            }

            if (str_starts_with($ref, '$')) {
                $name = substr($ref, 1);
                if ($name === 'user.authenticated') {
                    continue;
                }
                $ns = explode('.', $name, 2)[0];
                if (($ns === 'context' || $ns === 'user') && ! isset($knownReferences[$ref])) {
                    $diagnostics[] = $this->diagnostic(
                        'E_UNKNOWN_REFERENCE',
                        'error',
                        $fieldPath,
                        FormulaException::unknownReference($ref)->getMessage(),
                    );
                }

                continue;
            }

            if (! isset($knownReferences[$ref])) {
                $diagnostics[] = $this->diagnostic(
                    'E_UNKNOWN_REFERENCE',
                    'error',
                    $fieldPath,
                    FormulaException::unknownReference($ref)->getMessage(),
                );
            }
        }
    }

    /**
     * @param  'error'|'warning'  $severity
     * @param  array<string, mixed>|null  $meta
     * @return array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}
     */
    private function diagnostic(
        string $rule,
        string $severity,
        ?string $path,
        string $message,
        ?array $meta = null,
    ): array {
        return [
            'rule' => $rule,
            'severity' => $severity,
            'path' => $path,
            'message' => $message,
            'meta' => $meta !== null && $meta !== [] ? $meta : new stdClass,
        ];
    }
}
