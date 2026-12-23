<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Ux;

final readonly class BrandingRejected
{
    /**
     * @param  list<array{fg: string, bg: string, ratio: float, required: float, pass: bool}>  $failures
     */
    public function __construct(
        public int|string|null $tenantId,
        public string $formKey,
        public array $failures,
    ) {}
}
