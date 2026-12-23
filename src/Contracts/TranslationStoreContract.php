<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface TranslationStoreContract
{
    /**
     * Load localized strings keyed by translation key.
     *
     * @return array<string, string>
     */
    public function load(string $formKey, string $locale, int|string|null $tenantId): array;

    /**
     * Persist localized string entries and return an import summary.
     *
     * @param  array<string, string>  $entries
     * @return array{
     *     imported: int,
     *     skipped: int,
     *     warnings: list<string>,
     *     errors: list<string>,
     * }
     */
    public function put(string $formKey, string $locale, array $entries, int|string|null $tenantId): array;
}
