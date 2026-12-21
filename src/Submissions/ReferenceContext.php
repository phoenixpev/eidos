<?php

declare(strict_types=1);

namespace Eidos\Forms\Submissions;

final readonly class ReferenceContext
{
    public function __construct(
        public string $formKey,
        public ?string $tenantId,
        public string $prefix,
        public int $attempt,
    ) {}
}
