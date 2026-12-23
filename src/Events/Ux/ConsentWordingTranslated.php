<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Ux;

final readonly class ConsentWordingTranslated
{
    /**
     * @param  list<string>  $keys
     */
    public function __construct(
        public string $formKey,
        public string $locale,
        public array $keys,
        public int|string|null $tenantId = null,
    ) {}
}
