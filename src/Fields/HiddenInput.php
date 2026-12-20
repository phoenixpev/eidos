<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class HiddenInput extends AbstractField
{
    public function getComponent(): string
    {
        return 'hidden';
    }
}
