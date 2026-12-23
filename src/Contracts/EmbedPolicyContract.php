<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Forms\AbstractForm;

interface EmbedPolicyContract
{
    /**
     * Return validated exact origins permitted to embed the form for the given tenant.
     *
     * @return list<string>
     */
    public function allowedOrigins(AbstractForm $form, int|string|null $tenantId): array;

    public function allows(AbstractForm $form, string $origin, int|string|null $tenantId): bool;
}
