<?php

declare(strict_types=1);

use Eidos\Forms\Rector\Rules\ClosureCanSeeToAbilityRule;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

final class ClosureCanSeeToAbilityRector extends AbstractRector
{
    private readonly ClosureCanSeeToAbilityRule $rule;

    public function __construct()
    {
        $this->rule = new ClosureCanSeeToAbilityRule;
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition('Simplify single-expression canSee/canEdit ability closures to ability strings', []);
    }

    /**
     * @return list<class-string<Node>>
     */
    public function getNodeTypes(): array
    {
        return [MethodCall::class];
    }

    public function refactor(Node $node): ?Node
    {
        if (! $node instanceof MethodCall || ! $node->name instanceof Identifier) {
            return null;
        }

        if (! $this->rule->isTargetMethod($node->name->toString())) {
            return null;
        }

        $args = $node->getArgs();
        if (count($args) !== 1 || ! $args[0]->value instanceof ArrowFunction) {
            return null;
        }

        $arrow = $args[0]->value;
        if (count($arrow->params) !== 1 || ! $arrow->params[0]->var instanceof Variable || ! is_string($arrow->params[0]->var->name)) {
            return null;
        }

        $paramName = $arrow->params[0]->var->name;
        if (! $arrow->expr instanceof MethodCall || ! $arrow->expr->name instanceof Identifier || $arrow->expr->name->toString() !== 'can') {
            return null;
        }

        if (! $arrow->expr->var instanceof Variable || $arrow->expr->var->name !== $paramName) {
            return null;
        }

        $canArgs = $arrow->expr->getArgs();
        if (count($canArgs) !== 1 || ! $canArgs[0]->value instanceof String_) {
            return null;
        }

        $args[0]->value = new String_($canArgs[0]->value->value);

        return $node;
    }
}
