<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface ConditionDescriberContract
{
    /**
     * Translate a condition AST into a concise, localized human-readable sentence.
     *
     * @param  array<string, mixed>  $ast
     * @param  array<string, mixed>  $schema
     */
    public function describe(array $ast, array $schema, string $locale): ?string;
}
