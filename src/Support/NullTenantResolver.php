<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Contracts\TenantResolverContract;
use Illuminate\Http\Request;

final class NullTenantResolver implements TenantResolverContract
{
    public function resolve(?Request $request = null): int|string|null
    {
        return null;
    }
}
