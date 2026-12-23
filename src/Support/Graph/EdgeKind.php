<?php

declare(strict_types=1);

namespace Eidos\Forms\Support\Graph;

enum EdgeKind: string
{
    case Visible = 'condition.visible';
    case Hidden = 'condition.hidden';
    case Disabled = 'condition.disabled';
    case Readonly = 'condition.readonly';
    case Required = 'condition.required';
    case Fetch = 'condition.fetch';
    case Override = 'condition.override';
    case Formula = 'formula';
    case DependsOn = 'remote.depends_on';
    case LookupMapsTo = 'lookup.maps_to';
    case DefaultFrom = 'default_from';
    case Piping = 'piping';
    case CountFrom = 'count_from';
    case ServerCondition = 'server_condition';

    public function isValueFlow(): bool
    {
        return match ($this) {
            self::Formula,
            self::LookupMapsTo,
            self::DefaultFrom,
            self::CountFrom => true,
            default => false,
        };
    }
}
