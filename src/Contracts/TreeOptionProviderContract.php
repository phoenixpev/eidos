<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;

interface TreeOptionProviderContract extends OptionProviderContract
{
    /**
     * Direct children of $parent (null returns root nodes).
     * Items should carry TreeOptionItem metadata (e.g. hasChildren) via TreeOptionItem::toOptionItem().
     */
    public function children(int|string|null $parent, OptionContext $context): OptionCollection;

    /**
     * Ancestor chains for the given values, root-first, excluding the value itself.
     *
     * @param  array<int, int|string>  $values
     * @return array<int|string, list<OptionItem>>
     */
    public function ancestors(array $values, OptionContext $context): array;
}
