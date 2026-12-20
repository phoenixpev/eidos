<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

final class TableRepeater extends Repeater
{
    public function getComponent(): string
    {
        return 'table_repeater';
    }
}
