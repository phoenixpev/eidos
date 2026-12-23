<?php

declare(strict_types=1);

namespace Eidos\Forms\Duplicates;

use Illuminate\Contracts\Auth\Authenticatable;

final readonly class DuplicateQuery
{
    /**
     * @param  array<string, mixed>  $values  Normalized field values keyed by field path.
     */
    public function __construct(
        public array $values,
        public string $formKey,
        public string|int|null $tenantId,
        public ?Authenticatable $user,
        public string|int|null $ignoreKey,
        public int $limit = 50,
    ) {}
}
