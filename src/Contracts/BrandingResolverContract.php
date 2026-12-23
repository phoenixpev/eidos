<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Forms\AbstractForm;

interface BrandingResolverContract
{
    /**
     * Resolve runtime branding configuration for the form and tenant, or null for theme defaults.
     *
     * @return array<string, mixed>|null
     */
    public function resolve(AbstractForm $form, int|string|null $tenantId): ?array;
}
