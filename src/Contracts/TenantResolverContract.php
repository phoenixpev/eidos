<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Illuminate\Http\Request;

interface TenantResolverContract
{
    /**
     * Resolve the current tenant identifier for the active request/context, or null in single-tenant mode.
     */
    public function resolve(?Request $request = null): int|string|null;
}
