<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Ux;

final readonly class FilterPresetDeleted
{
    public function __construct(
        public string $presetId,
        public string $formKey,
        public int|string|null $tenantId = null,
    ) {}
}
