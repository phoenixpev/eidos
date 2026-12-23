<?php

declare(strict_types=1);

namespace Eidos\Forms\Rector\Rules;

/**
 * Pure rule specification for renaming dot-path keys inside config/form-builder.php.
 * Executed via rector/rules/FormBuilderConfigKeyRenameRector.php when optional `rector/rector` is installed.
 */
final class FormBuilderConfigKeyRenameRule
{
    /**
     * @param  array<string, string>  $renames  Map of old dot-path => new dot-path
     */
    public function __construct(
        private readonly array $renames = [],
    ) {}

    public function isConfigFile(string $filePath): bool
    {
        $normalized = str_replace('\\', '/', $filePath);

        return str_ends_with($normalized, 'config/form-builder.php');
    }

    public function renamedKey(string $dotPath): ?string
    {
        return $this->renames[$dotPath] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function renames(): array
    {
        return $this->renames;
    }
}
