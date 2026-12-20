<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Support;

use Eidos\Forms\Fields\AbstractField;

final class EmptyPropsTestField extends AbstractField
{
    public function getComponent(): string
    {
        return 'empty-props-test';
    }
}
