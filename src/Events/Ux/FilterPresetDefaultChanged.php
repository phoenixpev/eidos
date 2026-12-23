<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Ux;

final readonly class FilterPresetDefaultChanged
{
    public function __construct(
        public string $formKey,
        public ?string $presetRef,
        public int|string|null $tenantId = null,
        public ?string $ownerType = null,
        public ?string $ownerId = null,
    ) {}
}
