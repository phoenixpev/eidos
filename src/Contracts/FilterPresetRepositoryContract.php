<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;

interface FilterPresetRepositoryContract
{
    /**
     * List visible filter presets (system, own, and shared) for the form, user, and tenant.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function listFor(string $formKey, ?Authenticatable $user, int|string|null $tenantId): Collection;

    /**
     * Create or update a persisted filter preset and return its normalized representation.
     *
     * @param  array{
     *     id?: string|null,
     *     formKey: string,
     *     ownerType: string,
     *     ownerId: string,
     *     tenantId?: int|string|null,
     *     name: string,
     *     slug?: string|null,
     *     values: array<string, mixed>,
     *     isShared?: bool,
     *     isDefault?: bool,
     *     schemaHash?: string|null,
     * }  $data
     * @return array<string, mixed>
     */
    public function save(array $data): array;

    public function delete(string $presetId): void;

    public function setDefault(string $formKey, Authenticatable $user, ?string $presetRef, int|string|null $tenantId): void;
}
