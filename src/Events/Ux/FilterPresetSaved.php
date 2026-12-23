<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Ux;

final readonly class FilterPresetSaved
{
    public function __construct(
        public string $presetId,
        public string $formKey,
        public string $visibility,
        public int|string|null $tenantId = null,
        public ?string $ownerType = null,
        public ?string $ownerId = null,
    ) {}
}
