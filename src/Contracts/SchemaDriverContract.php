<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Forms\AbstractForm;

interface SchemaDriverContract
{
    public function name(): string;

    /**
     * Resolve the ordered schema node tree for the given form and optional tenant context.
     *
     * @return list<NodeContract>
     */
    public function resolve(AbstractForm $form, int|string|null $tenantId = null): array;

    /**
     * Return a deterministic SHA-256 fingerprint representing the active schema source/version for caching.
     */
    public function fingerprint(AbstractForm $form, int|string|null $tenantId = null): string;
}
