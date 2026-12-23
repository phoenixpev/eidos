<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Ux;

final readonly class BlankFormPrinted
{
    public function __construct(
        public string $formKey,
        public string $format,
        public string $locale,
        public bool $guest,
        public int|string|null $tenantId = null,
        public ?string $actorType = null,
        public ?string $actorId = null,
    ) {}
}
