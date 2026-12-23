<?php

declare(strict_types=1);

namespace Eidos\Forms\PHPStan\Rules;

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Enums\Operator;
use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Validates operator string literals passed to Condition::where()/whereField().
 *
 * @implements Rule<StaticCall>
 */
final class OperatorLiteralRule implements Rule
{
    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    /**
     * @param  StaticCall  $node
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node->class instanceof Name || ! $node->name instanceof Identifier) {
            return [];
        }

        $className = $scope->resolveName($node->class);
        if ($className !== Condition::class) {
            return [];
        }

        $method = $node->name->toString();
        if ($method !== 'where' && $method !== 'whereField') {
            return [];
        }

        $args = $node->getArgs();
        if (! isset($args[1])) {
            return [];
        }

        $operatorType = $scope->getType($args[1]->value);
        $constantStrings = $operatorType->getConstantStrings();
        if ($constantStrings === []) {
            return [];
        }

        $validOperators = array_map(
            static fn (Operator $op): string => $op->value,
            Operator::cases(),
        );

        $errors = [];
        foreach ($constantStrings as $constantString) {
            $value = $constantString->getValue();
            if (! in_array($value, $validOperators, true)) {
                $errors[] = RuleErrorBuilder::message(sprintf(
                    'Unknown condition operator "%s" passed to Condition::%s().',
                    $value,
                    $method,
                ))
                    ->identifier('formBuilder.unknownOperator')
                    ->build();
            }
        }

        return $errors;
    }
}
