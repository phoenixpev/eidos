<?php

declare(strict_types=1);

namespace Eidos\Forms\PHPStan\Rules;

use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\PHPStan\Manifest\ManifestRepository;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Validates formula string literals and referenced field/variable names using FormulaParser.
 *
 * @implements Rule<MethodCall>
 */
final class FormulaReferenceRule implements Rule
{
    /** @var array<string, int> */
    private const WATCHED_METHODS = [
        'formula' => 0,
        'computedVariable' => 1,
        'defaultFromFormula' => 0,
        'computedFormula' => 0,
    ];

    /** @var list<string> */
    private const RESERVED_PREFIXES = [
        '$context.',
        '$user.',
        '$submission.',
        '$quiz.',
        '$score',
    ];

    public function __construct(
        private readonly ManifestRepository $manifest,
        private readonly bool $checkFormulas = true,
    ) {}

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    /**
     * @param  MethodCall  $node
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $this->checkFormulas || ! $node->name instanceof Identifier) {
            return [];
        }

        $methodName = $node->name->toString();
        if (! array_key_exists($methodName, self::WATCHED_METHODS)) {
            return [];
        }

        $argIndex = self::WATCHED_METHODS[$methodName];
        $args = $node->getArgs();
        if (! isset($args[$argIndex])) {
            return [];
        }

        $constantStrings = $scope->getType($args[$argIndex]->value)->getConstantStrings();
        if ($constantStrings === []) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        $this->manifest->trackDependency($scope);
        $entry = null;
        if ($classReflection !== null && $classReflection->isSubclassOf(AbstractForm::class) && ! $this->manifest->isStale($classReflection->getName())) {
            $entry = $this->manifest->getForm($classReflection->getName());
        }

        $knownPaths = is_array($entry['paths'] ?? null) ? array_values(array_filter($entry['paths'], 'is_string')) : null;
        $knownVars = is_array($entry['computedVariables'] ?? null) ? array_values(array_filter($entry['computedVariables'], 'is_string')) : null;
        $parser = new FormulaParser;
        $errors = [];

        foreach ($constantStrings as $constantString) {
            $expression = $constantString->getValue();

            try {
                $ast = $parser->parse($expression);
            } catch (FormulaException $v1Error) {
                try {
                    $ast = $parser->parseV2($expression);
                } catch (FormulaException) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Invalid formula syntax in %s(): %s',
                        $methodName,
                        $v1Error->getMessage(),
                    ))
                        ->identifier('formBuilder.formulaSyntax')
                        ->build();

                    continue;
                }
            }

            if ($knownPaths === null || $knownVars === null || $classReflection === null) {
                continue;
            }

            $deps = $ast->getDependencies();
            foreach ($deps['fields'] as $fieldRef) {
                if ($fieldRef === '$index' || $this->isReservedRuntime($fieldRef) || str_starts_with($fieldRef, '$.') || str_starts_with($fieldRef, '../')) {
                    continue;
                }

                $normalized = preg_replace('/(?<=\.)\d+(?=\.|\z)/', '*', $fieldRef) ?? $fieldRef;
                if (! in_array($normalized, $knownPaths, true)) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Formula in %s() references unknown field path "%s" in %s.',
                        $methodName,
                        $fieldRef,
                        $classReflection->getName(),
                    ))
                        ->identifier('formBuilder.unknownFieldPath')
                        ->build();
                }
            }

            foreach ($deps['variables'] as $varName) {
                if (! in_array($varName, $knownVars, true)) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Formula in %s() references unknown computed variable "$%s" in %s.',
                        $methodName,
                        $varName,
                        $classReflection->getName(),
                    ))
                        ->identifier('formBuilder.unknownComputedVariable')
                        ->build();
                }
            }
        }

        return $errors;
    }

    private function isReservedRuntime(string $ref): bool
    {
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if ($ref === $prefix || str_starts_with($ref, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
