<?php

declare(strict_types=1);

namespace Eidos\Forms\FilterPresets;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\FilterPresetRepositoryContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Events\Ux\FilterPresetDefaultChanged;
use Eidos\Forms\Events\Ux\FilterPresetDeleted;
use Eidos\Forms\Events\Ux\FilterPresetSaved;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Models\FormFilterPreset;
use Eidos\Forms\Models\FormFilterPresetDefault;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class FilterPresetRepository implements FilterPresetRepositoryContract
{
    public const int MAX_NAME_LENGTH = 120;

    public const int MAX_SLUG_LENGTH = 140;

    public const int MAX_PRESET_REF_LENGTH = 160;

    public function __construct(
        private readonly ?Container $container = null,
    ) {}

    /**
     * List visible filter presets (system, own, and shared) for the form, user, and tenant.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function listFor(string $formKey, ?Authenticatable $user, int|string|null $tenantId): Collection
    {
        return $this->listForForm($formKey, $user, $tenantId, systemPresets: [], currentSchemaHash: null);
    }

    /**
     * @param  list<FilterPresetDefinition>  $systemPresets
     * @return Collection<int, array<string, mixed>>
     */
    public function listForForm(
        string $formKey,
        ?Authenticatable $user,
        int|string|null $tenantId,
        array $systemPresets = [],
        ?string $currentSchemaHash = null,
    ): Collection {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $showOwner = $this->readBoolConfig('form-builder.filter_presets.show_owner', false);
        [$ownerType, $ownerId] = $user !== null ? self::extractOwner($user) : [null, null];

        /** @var list<array<string, mixed>> $items */
        $items = [];

        foreach ($systemPresets as $definition) {
            $items[] = [
                'ref' => $definition->getRef(),
                'name' => $definition->getLabel(),
                'source' => 'system',
                'visibility' => FormFilterPreset::VISIBILITY_SHARED,
                'values' => $definition->resolveValues($user),
                'stale' => false,
                'owner' => null,
                'editable' => false,
            ];
        }

        $query = FormFilterPreset::query()
            ->where('form_key', $formKey)
            ->orderBy('position')
            ->orderBy('name');

        if ($normalizedTenant !== null) {
            $query->where('tenant_id', $normalizedTenant);
        } else {
            $query->whereNull('tenant_id');
        }

        $query->where(static function ($scoped) use ($ownerType, $ownerId): void {
            $scoped->where('visibility', FormFilterPreset::VISIBILITY_SHARED);
            if ($ownerType !== null && $ownerId !== null) {
                $scoped->orWhere(static function ($own) use ($ownerType, $ownerId): void {
                    $own->where('owner_type', $ownerType)->where('owner_id', $ownerId);
                });
            }
        });

        foreach ($query->get() as $preset) {
            $isOwn = $ownerType !== null
                && $ownerId !== null
                && hash_equals($preset->owner_type, $ownerType)
                && hash_equals($preset->owner_id, $ownerId);

            $stale = $currentSchemaHash !== null
                && $preset->schema_hash !== null
                && ! hash_equals($currentSchemaHash, $preset->schema_hash);

            $items[] = $this->serializeModel($preset, $isOwn, $stale, $showOwner);
        }

        return new Collection($items);
    }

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
    public function save(array $data): array
    {
        $normalizedTenant = TenantContext::normalize($data['tenantId'] ?? null);
        $formKey = trim($data['formKey']);
        $ownerType = trim($data['ownerType']);
        $ownerId = trim($data['ownerId']);
        $name = mb_substr(trim($data['name']), 0, self::MAX_NAME_LENGTH, 'UTF-8');

        if ($name === '') {
            throw new InvalidArgumentException('Filter preset name is required.');
        }

        $rawSlug = isset($data['slug']) && is_string($data['slug']) && trim($data['slug']) !== ''
            ? trim($data['slug'])
            : Str::slug($name);
        $slug = substr($rawSlug !== '' ? $rawSlug : 'preset', 0, self::MAX_SLUG_LENGTH);
        $visibility = ($data['isShared'] ?? false) === true
            ? FormFilterPreset::VISIBILITY_SHARED
            : FormFilterPreset::VISIBILITY_PRIVATE;
        $schemaHash = isset($data['schemaHash']) && is_string($data['schemaHash']) && strlen($data['schemaHash']) === 64
            ? $data['schemaHash']
            : null;
        $presetId = isset($data['id']) && is_string($data['id']) && trim($data['id']) !== ''
            ? trim($data['id'])
            : null;

        $scopeHash = ScopeHash::make(
            $normalizedTenant,
            $formKey,
            json_encode([$ownerType, $ownerId], JSON_THROW_ON_ERROR),
            $slug,
        );

        /** @var FormFilterPreset $preset */
        $preset = DB::transaction(function () use (
            $presetId,
            $normalizedTenant,
            $formKey,
            $ownerType,
            $ownerId,
            $name,
            $slug,
            $visibility,
            $data,
            $schemaHash,
            $scopeHash,
        ): FormFilterPreset {
            if ($presetId !== null) {
                $existing = FormFilterPreset::query()->whereKey($presetId)->first();
                if (! $existing instanceof FormFilterPreset) {
                    throw new InvalidArgumentException("Filter preset [{$presetId}] not found.");
                }

                $duplicate = FormFilterPreset::query()
                    ->where('scope_hash', $scopeHash)
                    ->whereKeyNot($presetId)
                    ->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'name' => ['A filter preset with this name already exists.'],
                    ]);
                }

                $existing->fill([
                    'name' => $name,
                    'slug' => $slug,
                    'visibility' => $visibility,
                    'values' => $data['values'],
                    'schema_hash' => $schemaHash ?? $existing->schema_hash,
                    'scope_hash' => $scopeHash,
                ]);
                $existing->save();

                return $existing;
            }

            $maxPerUser = $this->readPositiveIntConfig('form-builder.filter_presets.max_per_user', 50);
            $countQuery = FormFilterPreset::query()
                ->where('form_key', $formKey)
                ->where('owner_type', $ownerType)
                ->where('owner_id', $ownerId);
            if ($normalizedTenant !== null) {
                $countQuery->where('tenant_id', $normalizedTenant);
            } else {
                $countQuery->whereNull('tenant_id');
            }

            if ($countQuery->count() >= $maxPerUser) {
                throw ValidationException::withMessages([
                    'name' => ["You have reached the maximum of {$maxPerUser} saved filter presets."],
                ]);
            }

            if (FormFilterPreset::query()->where('scope_hash', $scopeHash)->exists()) {
                throw ValidationException::withMessages([
                    'name' => ['A filter preset with this name already exists.'],
                ]);
            }

            $created = new FormFilterPreset([
                'scope_hash' => $scopeHash,
                'tenant_id' => $normalizedTenant,
                'form_key' => $formKey,
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'name' => $name,
                'slug' => $slug,
                'visibility' => $visibility,
                'values' => $data['values'],
                'schema_hash' => $schemaHash,
                'position' => 0,
            ]);
            $created->save();

            return $created;
        });

        if (($data['isDefault'] ?? false) === true) {
            $defaultScopeHash = ScopeHash::make($normalizedTenant, $formKey, $ownerType, $ownerId);
            FormFilterPresetDefault::query()->updateOrCreate(
                ['scope_hash' => $defaultScopeHash],
                [
                    'tenant_id' => $normalizedTenant,
                    'form_key' => $formKey,
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId,
                    'preset_ref' => $preset->id,
                ],
            );
        }

        $this->dispatchEvent(new FilterPresetSaved(
            presetId: $preset->id,
            formKey: $preset->form_key,
            visibility: $preset->visibility,
            tenantId: $preset->tenant_id,
            ownerType: $preset->owner_type,
            ownerId: $preset->owner_id,
        ));

        return $this->serializeModel($preset, isOwn: true, stale: false, showOwner: false);
    }

    public function delete(string $presetId): void
    {
        $preset = FormFilterPreset::query()->whereKey($presetId)->first();
        if (! $preset instanceof FormFilterPreset) {
            return;
        }

        $formKey = $preset->form_key;
        $tenantId = $preset->tenant_id;

        DB::transaction(static function () use ($preset): void {
            $preset->delete();
        });

        $this->dispatchEvent(new FilterPresetDeleted(
            presetId: $presetId,
            formKey: $formKey,
            tenantId: $tenantId,
        ));
    }

    public function setDefault(string $formKey, Authenticatable $user, ?string $presetRef, int|string|null $tenantId): void
    {
        $normalizedTenant = TenantContext::normalize($tenantId);
        [$ownerType, $ownerId] = self::extractOwner($user);

        if ($presetRef !== null) {
            $presetRef = trim($presetRef);
            if ($presetRef === '') {
                $presetRef = null;
            } elseif (strlen($presetRef) > self::MAX_PRESET_REF_LENGTH) {
                throw new InvalidArgumentException('Filter preset reference exceeds maximum length of '.self::MAX_PRESET_REF_LENGTH.' characters.');
            }
        }

        $scopeHash = ScopeHash::make($normalizedTenant, $formKey, $ownerType, $ownerId);

        FormFilterPresetDefault::query()->updateOrCreate(
            ['scope_hash' => $scopeHash],
            [
                'tenant_id' => $normalizedTenant,
                'form_key' => $formKey,
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'preset_ref' => $presetRef,
            ],
        );

        $this->dispatchEvent(new FilterPresetDefaultChanged(
            formKey: $formKey,
            presetRef: $presetRef,
            tenantId: $normalizedTenant,
            ownerType: $ownerType,
            ownerId: $ownerId,
        ));
    }

    /**
     * Resolve effective default preset: user default -> system default -> null.
     * An explicit row with `preset_ref = NULL` means "no default".
     * Stale references to deleted presets are cleaned lazily and fall back to the system default.
     *
     * @param  list<FilterPresetDefinition>  $systemPresets
     */
    public function resolveEffectiveDefault(
        string $formKey,
        ?Authenticatable $user,
        int|string|null $tenantId,
        array $systemPresets = [],
    ): ?string {
        $systemDefault = null;
        $systemRefs = [];
        foreach ($systemPresets as $definition) {
            $systemRefs[$definition->getRef()] = true;
            if ($definition->isDefault() && $systemDefault === null) {
                $systemDefault = $definition->getRef();
            }
        }

        if ($user === null) {
            return $systemDefault;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        [$ownerType, $ownerId] = self::extractOwner($user);
        $scopeHash = ScopeHash::make($normalizedTenant, $formKey, $ownerType, $ownerId);

        $row = FormFilterPresetDefault::query()->where('scope_hash', $scopeHash)->first();
        if (! $row instanceof FormFilterPresetDefault) {
            return $systemDefault;
        }

        if ($row->preset_ref === null) {
            // Explicit user choice: no default.
            return null;
        }

        if (str_starts_with($row->preset_ref, 'system:')) {
            if (isset($systemRefs[$row->preset_ref])) {
                return $row->preset_ref;
            }

            $row->delete();

            return $systemDefault;
        }

        $presetQuery = FormFilterPreset::query()
            ->whereKey($row->preset_ref)
            ->where('form_key', $formKey);
        if ($normalizedTenant !== null) {
            $presetQuery->where('tenant_id', $normalizedTenant);
        } else {
            $presetQuery->whereNull('tenant_id');
        }

        $preset = $presetQuery->first();
        if (! $preset instanceof FormFilterPreset) {
            $row->delete();

            return $systemDefault;
        }

        $isAccessible = $preset->visibility === FormFilterPreset::VISIBILITY_SHARED
            || (hash_equals($preset->owner_type, $ownerType) && hash_equals($preset->owner_id, $ownerId));

        if (! $isAccessible) {
            $row->delete();

            return $systemDefault;
        }

        return $preset->id;
    }

    /**
     * Drop unknown and `canSee`-pruned paths, then validate remaining values without `required` rules.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $authContext
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function sanitizeValues(AbstractForm $form, array $values, array $authContext = []): array
    {
        $fields = [];
        $this->collectVisibleFields($form->schema(), $authContext, null, $fields);

        $sanitized = [];
        $rules = [];
        $validationInput = [];

        foreach ($fields as $path => $field) {
            if (! PathResolver::exists($values, $path)) {
                continue;
            }

            $val = PathResolver::get($values, $path);
            PathResolver::set($sanitized, $path, $val);
            $validationInput[$path] = $val;

            $fieldRules = $this->stripRequiredRules($field->getRules($values));
            if ($fieldRules !== []) {
                $rules[$path] = $fieldRules;
            }
        }

        if ($rules !== []) {
            $container = $this->resolveContainer();
            if ($container->bound(ValidatorFactory::class)) {
                /** @var ValidatorFactory $factory */
                $factory = $container->make(ValidatorFactory::class);
                $validator = $factory->make($validationInput, $rules);
                if ($validator->fails()) {
                    throw new ValidationException($validator);
                }
            }
        }

        return $sanitized;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function extractOwner(Authenticatable $user): array
    {
        $ownerType = $user instanceof Model ? $user->getMorphClass() : $user::class;
        $rawId = $user instanceof Model ? $user->getKey() : $user->getAuthIdentifier();
        $ownerId = is_int($rawId) || is_string($rawId) ? (string) $rawId : '';

        if ($ownerId === '') {
            throw new InvalidArgumentException('Authenticated user identifier is required for filter presets.');
        }

        return [$ownerType, $ownerId];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeModel(FormFilterPreset $preset, bool $isOwn, bool $stale, bool $showOwner): array
    {
        $owner = null;
        if ($showOwner && ! $isOwn) {
            $owner = ['name' => $preset->owner_id];
        }

        return [
            'id' => $preset->id,
            'ref' => $preset->id,
            'name' => $preset->name,
            'slug' => $preset->slug,
            'source' => $isOwn ? 'own' : 'shared',
            'visibility' => $preset->visibility,
            'values' => $preset->values,
            'stale' => $stale,
            'owner' => $owner,
            'editable' => $isOwn,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, FieldContract>  $fields
     */
    private function collectVisibleFields(array $nodes, array $authContext, ?string $prefix, array &$fields): void
    {
        foreach ($nodes as $node) {
            if (! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;
                $this->collectVisibleFields($node->getChildren(), $authContext, $nextPrefix, $fields);

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = $prefix !== null && $prefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $node->getName())
                    : ($node->getPath() !== '' ? $node->getPath() : $node->getName());
                if ($path !== '') {
                    $fields[$path] = $node;
                }
            }
        }
    }

    /**
     * @param  list<mixed>  $rules
     * @return list<mixed>
     */
    private function stripRequiredRules(array $rules): array
    {
        $filtered = [];
        foreach ($rules as $rule) {
            if (is_string($rule)) {
                $base = strtolower(explode(':', trim($rule))[0]);
                if (in_array($base, ['required', 'required_if', 'required_unless', 'required_with', 'required_with_all', 'required_without', 'required_without_all', 'accepted', 'accepted_if', 'declined', 'declined_if', 'present'], true)) {
                    continue;
                }
            }

            $filtered[] = $rule;
        }

        return $filtered;
    }

    private function dispatchEvent(object $event): void
    {
        if ($this->resolveContainer()->bound('events')) {
            Event::dispatch($event);
        }
    }

    private function readBoolConfig(string $key, bool $default): bool
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    private function readPositiveIntConfig(string $key, int $default): int
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_int($value) && $value > 0
            ? $value
            : (is_numeric($value) && (int) $value > 0 ? (int) $value : $default);
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
