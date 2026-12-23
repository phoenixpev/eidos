<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows\Resolvers;

use Eidos\Forms\Contracts\ApproverResolverContract;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final readonly class HasRoleMethodResolver
{
    public function hasRole(Authenticatable $user, string $role): bool
    {
        if (method_exists($user, 'hasRole')) {
            return (bool) $user->hasRole($role);
        }

        return false;
    }

    /**
     * @return iterable<Authenticatable>|null
     */
    public function candidates(string $role, FormSubmission $submission): ?iterable
    {
        unset($submission);

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return null;
        }

        $modelClass = $container->make('config')->get('auth.providers.users.model');
        if (! is_string($modelClass) || $modelClass === '' || ! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            return null;
        }

        if (! method_exists($modelClass, 'scopeRole')) {
            return null;
        }

        /** @var class-string<Model> $modelClass */
        $query = $modelClass::query();

        $roleScope = [$query, 'role'];
        if (! is_callable($roleScope)) {
            return null;
        }

        $scoped = $roleScope($role);
        if (! $scoped instanceof Builder) {
            return null;
        }

        $results = [];
        foreach ($scoped->get() as $model) {
            if ($model instanceof Authenticatable) {
                $results[] = $model;
            }
        }

        return $results;
    }

    /**
     * Wrap a role check using the configured `workflows.role_resolver` class.
     */
    public static function forRole(string $role): ApproverResolverContract
    {
        return new RoleApproverResolver($role);
    }
}
