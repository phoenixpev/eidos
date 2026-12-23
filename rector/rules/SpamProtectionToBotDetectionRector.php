<?php

declare(strict_types=1);

use Eidos\Forms\Rector\Rules\SpamProtectionToBotDetectionRule;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Type\ObjectType;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

final class SpamProtectionToBotDetectionRector extends AbstractRector
{
    private readonly SpamProtectionToBotDetectionRule $rule;

    public function __construct()
    {
        $this->rule = new SpamProtectionToBotDetectionRule;
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition('Rename FormConfig::spamProtection() calls to botDetection()', []);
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

        if ($node->name->toString() !== SpamProtectionToBotDetectionRule::OLD_METHOD) {
            return null;
        }

        $matched = false;
        foreach (SpamProtectionToBotDetectionRule::TARGET_CLASSES as $className) {
            if ($this->isObjectType($node->var, new ObjectType($className))) {
                $matched = true;
                break;
            }
        }

        if (! $matched) {
            return null;
        }

        $node->name = new Identifier($this->rule->targetMethodName());

        return $node;
    }
}
