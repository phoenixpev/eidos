<?php

declare(strict_types=1);

use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Rector\Rules\StringOperatorToEnumRule;
use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

final class StringOperatorToEnumRector extends AbstractRector
{
    private readonly StringOperatorToEnumRule $rule;

    public function __construct()
    {
        $this->rule = new StringOperatorToEnumRule;
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition('Convert string condition operators to Operator enum cases', []);
    }

    /**
     * @return list<class-string<Node>>
     */
    public function getNodeTypes(): array
    {
        return [MethodCall::class, StaticCall::class];
    }

    public function refactor(Node $node): ?Node
    {
        if (! ($node instanceof MethodCall || $node instanceof StaticCall)) {
            return null;
        }

        if (! $node->name instanceof Identifier || ! in_array($node->name->toString(), StringOperatorToEnumRule::CONDITION_METHODS, true)) {
            return null;
        }

        $args = $node->getArgs();
        if (! isset($args[1]) || ! $args[1]->value instanceof String_) {
            return null;
        }

        $caseName = $this->rule->resolveCaseName($args[1]->value->value);
        if ($caseName === null) {
            return null;
        }

        $args[1]->value = new ClassConstFetch(new FullyQualified(Operator::class), new Identifier($caseName));

        return $node;
    }
}
