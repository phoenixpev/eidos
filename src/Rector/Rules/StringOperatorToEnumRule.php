<?php

declare(strict_types=1);

namespace Eidos\Forms\Rector\Rules;

use Eidos\Forms\Enums\Operator;

/**
 * Pure rule specification for converting string condition operators into Operator enum cases.
 * Executed via rector/rules/StringOperatorToEnumRector.php when optional `rector/rector` is installed.
 */
final class StringOperatorToEnumRule
{
    /** @var list<string> */
    public const array CONDITION_METHODS = [
        'where',
        'whereField',
        'visibleWhen',
        'hiddenWhen',
        'disabledWhen',
        'readonlyWhen',
        'requiredWhen',
        'fetchWhen',
    ];

    public function resolveEnumCase(string $literal): ?Operator
    {
        return Operator::tryFrom($literal);
    }

    public function resolveCaseName(string $literal): ?string
    {
        return $this->resolveEnumCase($literal)?->name;
    }
}
