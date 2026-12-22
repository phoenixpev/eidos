<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

final readonly class CapacityContext
{
    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public string $formKey,
        public string $fieldPath,
        public ?string $tenantId = null,
        public array $state = [],
        public array $context = [],
    ) {}
}
