<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows;

use Closure;
use Eidos\Forms\Contracts\ApproverResolverContract;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Workflows\Resolvers\AbilityApproverResolver;
use Eidos\Forms\Workflows\Resolvers\AnyOfApproverResolver;
use Eidos\Forms\Workflows\Resolvers\CallbackApproverResolver;
use Eidos\Forms\Workflows\Resolvers\RoleApproverResolver;
use Eidos\Forms\Workflows\Resolvers\UsersApproverResolver;
use Illuminate\Contracts\Auth\Authenticatable;

final class Approvers
{
    /**
     * @param  iterable<Authenticatable>|(Closure(FormSubmission): iterable<Authenticatable>)  $users
     */
    public static function users(iterable|Closure $users): ApproverResolverContract
    {
        return new UsersApproverResolver($users);
    }

    public static function ability(string $ability): ApproverResolverContract
    {
        return new AbilityApproverResolver($ability);
    }

    public static function role(string $role): ApproverResolverContract
    {
        return new RoleApproverResolver($role);
    }

    /**
     * @param  Closure(FormSubmission): iterable<Authenticatable>  $callback
     */
    public static function using(Closure $callback): ApproverResolverContract
    {
        return new CallbackApproverResolver($callback);
    }

    public static function anyOf(ApproverResolverContract ...$resolvers): ApproverResolverContract
    {
        return new AnyOfApproverResolver(...$resolvers);
    }
}
