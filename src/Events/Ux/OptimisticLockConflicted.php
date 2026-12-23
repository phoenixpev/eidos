<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Ux;

final readonly class OptimisticLockConflicted
{
    public function __construct(
        public string $formKey,
        public ?string $subjectType,
        public int|string|null $subjectId,
        public int|string|null $tenantId = null,
    ) {}
}
