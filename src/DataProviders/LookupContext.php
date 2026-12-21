<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

use Illuminate\Contracts\Auth\Authenticatable;

final readonly class LookupContext
{
    /**
     * @param  array<string, mixed>  $dependencies
     * @param  list<string>  $mapsTo
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public ?string $formId = null,
        public ?string $fieldPath = null,
        public ?string $ownerKey = null,
        public int|string|null $subjectId = null,
        public array $dependencies = [],
        public array $mapsTo = [],
        public int|string|null $tenantId = null,
        public ?Authenticatable $user = null,
        public array $meta = [],
    ) {}

    public function dependency(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->dependencies)
            ? $this->dependencies[$key]
            : $default;
    }
}
