<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Ux;

final readonly class BrandingContrastAdjusted
{
    /**
     * @param  list<string>  $tokens
     */
    public function __construct(
        public int|string|null $tenantId,
        public string $formKey,
        public array $tokens,
    ) {}
}
