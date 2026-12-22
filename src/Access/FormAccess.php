<?php

declare(strict_types=1);

namespace Eidos\Forms\Access;

use Closure;
use Eidos\Forms\Support\ScopeHash;

final class FormAccess
{
    public static function password(string|Closure|null $hash): PasswordAccessGate
    {
        return new PasswordAccessGate($hash);
    }

    public static function invitations(): InvitationAccessGate
    {
        return new InvitationAccessGate;
    }

    public static function onePerEmail(string $field = 'email'): OnePerEmailConstraint
    {
        return new OnePerEmailConstraint(
            field: $field,
            claimType: 'email',
        );
    }

    public static function onePerPhone(string $field = 'phone'): OnePerEmailConstraint
    {
        return new OnePerEmailConstraint(
            field: $field,
            claimType: 'phone',
        );
    }

    public static function sessionGrantKey(string $formKey, string $gate, ?string $tenantId = null): string
    {
        return 'form_builder.access.'.ScopeHash::make($tenantId, $formKey, 'access', $gate);
    }

    public static function invitationErrorKey(string $formKey, ?string $tenantId = null): string
    {
        return 'form_builder.invitation_error.'.ScopeHash::make($tenantId, $formKey, 'invitation_error', 'landing');
    }
}
