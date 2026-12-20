<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Enums\ClearWhenHidden;

interface FieldContract extends NodeContract
{
    public function getPath(): string;

    public function getComponent(): string;

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array;

    /**
     * @return array<string, string>
     */
    public function getValidationMessages(): array;

    public function getValidationAttribute(): ?string;

    /**
     * @return list<string|callable>
     */
    public function getSanitizers(): array;

    /**
     * @param  array<string, mixed>  $state
     */
    public function shouldSave(array $state): bool;

    public function isEncrypted(): bool;

    public function isRedacted(): bool;

    public function isSensitive(): bool;

    public function isExcludedFromDrafts(): bool;

    public function isExcludedFromAutosave(): bool;

    /**
     * @return list<string>
     */
    public function getAliases(): array;

    public function getCast(): ?CastContract;

    public function getClearWhenHidden(): ClearWhenHidden;
}
