<?php

declare(strict_types=1);

use Eidos\Forms\Rector\Rules\FormBuilderConfigKeyRenameRule;
use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use Rector\Contract\Rector\ConfigurableRectorInterface;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

final class FormBuilderConfigKeyRenameRector extends AbstractRector implements ConfigurableRectorInterface
{
    private FormBuilderConfigKeyRenameRule $rule;

    public function __construct()
    {
        $this->rule = new FormBuilderConfigKeyRenameRule;
    }

    /**
     * @param  array<mixed, mixed>  $configuration
     */
    public function configure(array $configuration): void
    {
        /** @var array<string, string> $renames */
        $renames = [];
        foreach ($configuration as $old => $new) {
            if (is_string($old) && is_string($new)) {
                $renames[$old] = $new;
            }
        }

        $this->rule = new FormBuilderConfigKeyRenameRule($renames);
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition('Rename dot-path keys in config/form-builder.php', []);
    }

    /**
     * @return list<class-string<Node>>
     */
    public function getNodeTypes(): array
    {
        return [Return_::class];
    }

    public function refactor(Node $node): ?Node
    {
        if (! $node instanceof Return_ || ! $node->expr instanceof Array_) {
            return null;
        }

        if (! $this->rule->isConfigFile($this->file->getFilePath())) {
            return null;
        }

        return $this->renameArrayKeys($node->expr, '') ? $node : null;
    }

    private function renameArrayKeys(Array_ $array, string $prefix): bool
    {
        $changed = false;
        foreach ($array->items as $item) {
            if (! $item instanceof ArrayItem || ! $item->key instanceof String_) {
                continue;
            }

            $key = $item->key->value;
            $dotPath = $prefix === '' ? $key : $prefix.'.'.$key;
            $replacement = $this->rule->renamedKey($dotPath);
            if ($replacement !== null) {
                $parts = explode('.', $replacement);
                $newLeaf = end($parts);
                if ($newLeaf !== $key) {
                    $item->key = new String_($newLeaf);
                    $changed = true;
                }
            }

            if ($item->value instanceof Array_) {
                $changed = $this->renameArrayKeys($item->value, $dotPath) || $changed;
            }
        }

        return $changed;
    }
}
