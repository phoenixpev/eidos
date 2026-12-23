<?php

declare(strict_types=1);

namespace Eidos\Forms\Policies;

use Eidos\Forms\Models\FormFilterPreset;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;

final class FilterPresetPolicy
{
    public const string MANAGE_SHARED_ABILITY = 'form-builder.manage-shared-presets';

    public function __construct(
        private readonly ?Container $container = null,
    ) {}

    public function view(Authenticatable $user, FormFilterPreset $preset): bool
    {
        if (! $this->matchesTenant($preset)) {
            return false;
        }

        if ($this->isOwner($user, $preset)) {
            return true;
        }

        return $preset->visibility === FormFilterPreset::VISIBILITY_SHARED;
    }

    public function update(Authenticatable $user, FormFilterPreset $preset): bool
    {
        if (! $this->matchesTenant($preset)) {
            return false;
        }

        if ($this->isOwner($user, $preset)) {
            return true;
        }

        return $preset->visibility === FormFilterPreset::VISIBILITY_SHARED
            && $this->allowsGate($user, self::MANAGE_SHARED_ABILITY);
    }

    public function delete(Authenticatable $user, FormFilterPreset $preset): bool
    {
        return $this->update($user, $preset);
    }

    public function share(Authenticatable $user, FormFilterPreset $preset): bool
    {
        if (! $this->matchesTenant($preset)) {
            return false;
        }

        if ($this->isOwner($user, $preset)) {
            return true;
        }

        return $this->allowsGate($user, self::MANAGE_SHARED_ABILITY);
    }

    private function isOwner(Authenticatable $user, FormFilterPreset $preset): bool
    {
        $ownerType = $user instanceof Model ? $user->getMorphClass() : $user::class;
        $rawId = $user instanceof Model ? $user->getKey() : $user->getAuthIdentifier();
        $ownerId = is_int($rawId) || is_string($rawId) ? (string) $rawId : '';

        return $ownerId !== ''
            && hash_equals($preset->owner_type, $ownerType)
            && hash_equals($preset->owner_id, $ownerId);
    }

    private function matchesTenant(FormFilterPreset $preset): bool
    {
        $container = $this->resolveContainer();
        $tenantContext = $container->bound(TenantContext::class)
            ? $container->make(TenantContext::class)
            : new TenantContext($container);

        $activeTenant = $tenantContext->resolveNormalized(enforceStrict: false);
        $presetTenant = TenantContext::normalize($preset->tenant_id);

        if ($activeTenant === null && $presetTenant === null) {
            return true;
        }

        return $activeTenant !== null && $presetTenant !== null && hash_equals($activeTenant, $presetTenant);
    }

    private function allowsGate(Authenticatable $user, string $ability): bool
    {
        $container = $this->resolveContainer();
        if (! $container->bound(GateContract::class)) {
            return false;
        }

        return $container->make(GateContract::class)->forUser($user)->allows($ability);
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
