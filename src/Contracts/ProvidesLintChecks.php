<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use stdClass;

interface ProvidesLintChecks
{
    /**
     * Return pure static lint diagnostics for this field without DB queries, HTTP calls, or auth closures.
     *
     * @param  array<string, mixed>  $context
     * @return list<array{
     *     rule: string,
     *     severity: 'error'|'warning',
     *     path: string|null,
     *     message: string,
     *     meta: array<string, mixed>|stdClass,
     * }>
     */
    public function lintIssues(string $path, array $context = []): array;
}
